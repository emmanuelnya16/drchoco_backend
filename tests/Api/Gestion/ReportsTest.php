<?php

namespace App\Tests\Api\Gestion;

use App\Entity\Admin;
use App\Tests\AdminReservationTestCase;

/**
 * Application Gestion, phase 3 (21/12/2026) : rapports par période civile à l'heure du Cameroun (jour, semaine du lundi
 * au dimanche, mois, trimestre, année), par boutique, ventes du site à côté de celles de la caisse, et historique des
 * actions par pages. Consultés par l'administration ; la caissière enregistre.
 */
final class ReportsTest extends AdminReservationTestCase
{
    private int $uuid = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $connection = $this->em()->getConnection();
        foreach (['gestion_events', 'gestion_payments', 'gestion_installments', 'gestion_debts', 'gestion_contacts', 'gestion_sales'] as $table) {
            $connection->executeStatement("DELETE FROM $table");
        }
        // Mercredi 16 décembre 2026, 10 h à Yaoundé (UTC+1)
        $this->clock = self::mockTime(new \DateTimeImmutable('2026-12-16T09:00:00Z'));
    }

    /** @return array{token: string, id: string} */
    private function cashier(string $owner, string $email, string $city): array
    {
        $data = $this->adminApi('POST', '/api/gestion/cashiers', $owner, ['name' => "Caisse $city", 'email' => $email, 'password' => 'Caisse-Choco-2026', 'city' => $city]);
        self::assertSame(201, $this->httpStatus(), json_encode($data));

        return ['token' => $this->tokenFor($this->em()->find(Admin::class, (int) $data['cashier']['id'])), 'id' => $data['cashier']['id']];
    }

    /** Vente à l'heure du Cameroun donnée. @param list<array{0: string, 1: int, 2: int}> $lines */
    private function sale(string $token, string $localTime, string $method, array $lines): string
    {
        $id = sprintf('5b1d0c3a-0000-4000-8000-%012d', ++$this->uuid);
        $data = $this->adminApi('POST', '/api/gestion/sales', $token, [
            'id'            => $id,
            'soldAt'        => (new \DateTimeImmutable($localTime, new \DateTimeZone('Africa/Douala')))->format(\DATE_ATOM),
            'sentAt'        => $this->clock->now()->format(\DATE_ATOM),
            'paymentMethod' => $method,
            'lines'         => array_map(static fn (array $l) => ['label' => $l[0], 'quantity' => $l[1], 'unitPrice' => $l[2]], $lines),
        ]);
        self::assertSame(201, $this->httpStatus(), json_encode($data));

        return $id;
    }

    /** @return array<string, mixed> */
    private function report(string $token, string $query): array
    {
        $data = $this->adminApi('GET', "/api/gestion/reports?$query", $token);
        self::assertSame(200, $this->httpStatus(), json_encode($data));

        return $data;
    }

    /** @return string jeton de la caissière de Yaoundé */
    private function seed(string $owner): string
    {
        $yaounde = $this->cashier($owner, 'awa@caisse.cm', 'Yaoundé');
        $douala = $this->cashier($owner, 'ben@caisse.cm', 'Douala');
        // Lundi 0 h 30 au Cameroun = dimanche 23 h 30 UTC : compte dans la semaine du lundi
        $this->sale($yaounde['token'], '2026-12-14 00:30', 'cash', [['Robe fille 6 ans', 1, 7_500]]);
        $this->sale($yaounde['token'], '2026-12-14 09:30', 'cash', [['Chemise lin blanche', 2, 15_000], ['Babouches cuir', 1, 12_000]]);
        $this->sale($douala['token'], '2026-12-15 11:00', 'mtn', [['Chemise lin blanche', 1, 15_000]]);
        $this->sale($yaounde['token'], '2026-12-16 08:15', 'orange', [['robe fille 6 ans', 2, 7_500]]);
        $cancelled = $this->sale($yaounde['token'], '2026-12-16 09:50', 'cash', [['Sac à main', 1, 10_000]]);
        $this->adminApi('POST', "/api/gestion/sales/$cancelled/cancel", $yaounde['token'], ['reason' => 'Erreur de saisie']);
        self::assertSame(200, $this->httpStatus());
        // Dimanche 13 décembre 23 h 30 au Cameroun : semaine précédente
        $this->sale($yaounde['token'], '2026-12-13 23:30', 'cash', [['Babouches cuir', 1, 12_000]]);
        // Novembre
        $this->sale($yaounde['token'], '2026-11-20 15:00', 'orange', [['Chemise lin blanche', 1, 15_000]]);

        return $yaounde['token'];
    }

    public function testWeekReportInCameroonTimeWithBreakdownsAndComparison(): void
    {
        $owner = $this->ownerToken();
        $this->seed($owner);

        $r = $this->report($owner, 'period=week&date=2026-12-16');
        self::assertSame(['kind' => 'week', 'from' => '2026-12-14', 'to' => '2026-12-20', 'current' => true], $r['period']);
        self::assertSame(['kind' => 'week', 'from' => '2026-12-07', 'to' => '2026-12-13'], $r['previous']);
        self::assertNull($r['next'], 'pas de semaine suivante : elle n’a pas commencé');
        self::assertSame('2026-12-16', $r['today']);

        $s = $r['sales'];
        self::assertSame([4, 7_500 + 42_000 + 15_000 + 15_000, 7, 1, 10_000], [$s['count'], $s['total'], $s['itemsCount'], $s['cancelledCount'], $s['cancelledTotal']]);
        self::assertSame(19_875, $s['average']);
        self::assertSame(['cash' => 49_500, 'orange' => 15_000, 'mtn' => 15_000], $s['byPayment']);
        self::assertSame([['city' => 'Yaoundé', 'count' => 3, 'total' => 64_500], ['city' => 'Douala', 'count' => 1, 'total' => 15_000]], $s['byCity']);
        self::assertSame(['Caisse Yaoundé', 'Caisse Douala'], array_column($s['byCashier'], 'name'));
        self::assertSame(['label' => 'Chemise lin blanche', 'quantity' => 3, 'total' => 45_000], $s['topArticles'][0]);
        self::assertSame(['label' => 'robe fille 6 ans', 'quantity' => 3, 'total' => 22_500], $s['topArticles'][1], 'même article malgré la casse, nom de la dernière vente');

        self::assertSame(['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20'], array_column($s['series'], 'key'));
        self::assertSame([49_500, 15_000, 15_000, 0, 0, 0, 0], array_column($s['series'], 'total'));
        self::assertSame(['count' => 1, 'total' => 12_000], $r['previousSales']);

        // Par boutique
        $douala = $this->report($owner, 'period=week&date=2026-12-16&city=Douala');
        self::assertSame(['Douala', 1, 15_000], [$douala['city'], $douala['sales']['count'], $douala['sales']['total']]);
    }

    public function testDayMonthQuarterAndYearBuckets(): void
    {
        $owner = $this->ownerToken();
        $this->seed($owner);

        $day = $this->report($owner, 'period=day&date=2026-12-14');
        self::assertCount(24, $day['sales']['series']);
        self::assertSame(['key' => '00', 'count' => 1, 'total' => 7_500], $day['sales']['series'][0]);
        self::assertSame(['key' => '09', 'count' => 1, 'total' => 42_000], $day['sales']['series'][9]);
        self::assertSame(['kind' => 'day', 'from' => '2026-12-15', 'to' => '2026-12-15'], $day['next']);
        self::assertSame(['count' => 1, 'total' => 12_000], $day['previousSales'], 'dimanche 13 au soir');

        $month = $this->report($owner, 'period=month');
        self::assertSame(['kind' => 'month', 'from' => '2026-12-01', 'to' => '2026-12-31', 'current' => true], $month['period']);
        self::assertCount(31, $month['sales']['series']);
        self::assertSame([5, 91_500], [$month['sales']['count'], $month['sales']['total']]);
        self::assertSame(['count' => 1, 'total' => 15_000], $month['previousSales']);

        $november = $this->report($owner, 'period=month&date=2026-11-03');
        self::assertSame(['kind' => 'month', 'from' => '2026-12-01', 'to' => '2026-12-31'], $november['next']);
        self::assertFalse($november['period']['current']);

        $quarter = $this->report($owner, 'period=quarter&date=2026-12-16');
        self::assertSame(['2026-10-01', '2026-12-31'], [$quarter['period']['from'], $quarter['period']['to']]);
        $weeks = array_column($quarter['sales']['series'], 'total', 'key');
        self::assertSame('2026-09-28', array_key_first($weeks), 'semaine du lundi qui contient le 1er octobre');
        self::assertSame('2026-12-28', array_key_last($weeks));
        self::assertSame(15_000, $weeks['2026-11-16']);
        self::assertSame(12_000, $weeks['2026-12-07']);
        self::assertSame(79_500, $weeks['2026-12-14']);
        self::assertSame(6, $quarter['sales']['count']);

        $year = $this->report($owner, 'period=year');
        self::assertSame(['2026-01', '2026-12'], [$year['sales']['series'][0]['key'], $year['sales']['series'][11]['key']]);
        self::assertCount(12, $year['sales']['series']);
        self::assertSame(15_000, $year['sales']['series'][10]['total']);
        self::assertSame(91_500, $year['sales']['series'][11]['total']);
    }

    public function testSuppliersAndPartnersInThePeriod(): void
    {
        $owner = $this->ownerToken();
        $writer = $this->cashier($owner, 'awa@caisse.cm', 'Yaoundé')['token'];
        $supplier = $this->adminApi('POST', '/api/gestion/contacts', $writer, ['kind' => 'supplier', 'name' => 'Ets Kamga Import'])['contact']['id'];
        $partner = $this->adminApi('POST', '/api/gestion/contacts', $writer, ['kind' => 'partner', 'name' => 'Boutique Mama Ngono'])['contact']['id'];
        $this->adminApi('POST', "/api/gestion/contacts/$supplier/debts", $writer, ['label' => 'Conteneur', 'amount' => 300_000, 'takenOn' => '2026-12-10', 'installments' => [['dueOn' => '2026-12-12', 'amount' => 300_000]]]);
        self::assertSame(201, $this->httpStatus());
        $this->adminApi('POST', "/api/gestion/contacts/$supplier/payments", $writer, ['amount' => 100_000, 'paidOn' => '2026-12-15', 'method' => 'cash']);
        $this->adminApi('POST', "/api/gestion/contacts/$partner/debts", $writer, ['label' => '20 robes', 'amount' => 50_000, 'takenOn' => '2026-12-01', 'installments' => [['dueOn' => '2026-12-31', 'amount' => 50_000]]]);
        $this->adminApi('POST', "/api/gestion/contacts/$partner/payments", $writer, ['amount' => 20_000, 'paidOn' => '2026-12-02', 'method' => 'orange']);
        self::assertSame(201, $this->httpStatus());

        $week = $this->report($owner, 'period=week')['contacts'];
        self::assertSame(['payments' => 100_000, 'paymentsCount' => 1, 'debts' => 0, 'debtsCount' => 0, 'remaining' => 200_000, 'overdue' => 200_000, 'advance' => 0], $week['supplier']);
        self::assertSame([0, 0, 30_000, 0], [$week['partner']['payments'], $week['partner']['debts'], $week['partner']['remaining'], $week['partner']['overdue']]);
        self::assertSame([['payment', 100_000, 'cash', 'Ets Kamga Import']], array_map(static fn (array $m) => [$m['type'], $m['amount'], $m['method'], $m['contact']['name']], $week['movements']['items']));

        $month = $this->report($owner, 'period=month')['contacts'];
        self::assertSame([100_000, 300_000], [$month['supplier']['payments'], $month['supplier']['debts']]);
        self::assertSame([20_000, 50_000], [$month['partner']['payments'], $month['partner']['debts']]);
        self::assertSame(['2026-12-15', '2026-12-10', '2026-12-02', '2026-12-01'], array_column($month['movements']['items'], 'day'));
        self::assertSame('Conteneur', $month['movements']['items'][1]['label']);
        self::assertFalse($month['movements']['truncated']);
    }

    public function testHistoryPagesAndFilters(): void
    {
        $owner = $this->ownerToken();
        $cashier = $this->seed($owner);
        $this->adminApi('POST', '/api/gestion/contacts', $cashier, ['kind' => 'supplier', 'name' => 'Ets Kamga Import']);
        self::assertSame(201, $this->httpStatus());

        $all = $this->adminApi('GET', '/api/gestion/events?limit=2', $owner);
        self::assertSame(200, $this->httpStatus());
        self::assertSame(['contact.created', 'sale.cancelled'], array_column($all['events'], 'action'));
        self::assertSame(['supplier', null], array_column($all['events'], 'contactKind'));
        self::assertNotNull($all['nextBefore']);
        $next = $this->adminApi('GET', '/api/gestion/events?limit=2&before=' . $all['nextBefore'], $owner);
        self::assertSame(['cashier.created', 'cashier.created'], array_column($next['events'], 'action'));
        self::assertNull($next['nextBefore']);

        $sales = $this->adminApi('GET', '/api/gestion/events?type=sales', $owner);
        self::assertSame(['sale.cancelled'], array_column($sales['events'], 'action'));
        self::assertStringContainsString('10 000', str_replace("\u{202F}", ' ', $sales['events'][0]['label']));
        self::assertSame(10_000, $sales['events'][0]['amount']);
        $team = $this->adminApi('GET', '/api/gestion/events?type=team', $owner);
        self::assertCount(2, $team['events']);

        $this->adminApi('GET', '/api/gestion/events?type=x', $owner);
        self::assertSame(422, $this->httpStatus());
    }

    public function testOnlineSalesSitNextToTheShopSales(): void
    {
        $owner = $this->ownerToken();
        $this->seed($owner);
        $client = $this->loginNamed();
        $paid = $this->reserve($client, $this->pickup(self::YDE_VARIANT, 2))['ref'];
        $this->uploadProof($client, $paid, $this->file(self::pngWithText('Comment', 'preuve ' . $paid)), ['operator' => 'orange', 'payerPhone' => '670000002']);
        self::assertSame(201, $this->httpStatus());
        $this->adminApi('POST', "/api/admin/reservations/$paid/validate-payment", $owner, []);
        self::assertSame(200, $this->httpStatus());
        // Réservée, pas encore payée : ne compte pas
        $this->reserve($this->loginNamed('+237690000077', 'Awa'), $this->pickup(self::YDE_VARIANT, 1));
        $amount = (int) $this->em()->getConnection()->fetchOne('SELECT SUM(i.unit_price * i.quantity) FROM reservation_items i INNER JOIN reservations r ON r.id = i.reservation_id WHERE r.ref = ?', [$paid]);
        self::assertGreaterThan(0, $amount);

        $week = $this->report($owner, 'period=week');
        self::assertSame([1, $amount, 2], [$week['online']['count'], $week['online']['total'], $week['online']['itemsCount']]);
        self::assertSame([['city' => 'Yaoundé', 'count' => 1, 'total' => $amount]], $week['online']['byCity']);
        self::assertSame($amount, array_column($week['online']['series'], 'total', 'key')['2026-12-16']);
        self::assertSame(['count' => 0, 'total' => 0], $week['previousOnline']);
        self::assertSame(79_500, $week['sales']['total'], 'la caisse ne change pas');

        // Par boutique ; le jour suivant, rien
        self::assertSame(0, $this->report($owner, 'period=week&city=Douala')['online']['total']);
        self::assertSame($amount, $this->report($owner, 'period=day&city=' . urlencode('Yaoundé'))['online']['total']);
        self::assertSame(['count' => 1, 'total' => $amount], $this->report($owner, 'period=week&date=2026-12-21')['previousOnline']);
    }

    public function testValidationAndAccess(): void
    {
        $owner = $this->ownerToken();
        $this->adminApi('GET', '/api/gestion/reports?period=decade', $owner);
        self::assertSame(422, $this->httpStatus());
        $this->adminApi('GET', '/api/gestion/reports?period=day&date=2026-02-30', $owner);
        self::assertSame(422, $this->httpStatus());
        $this->adminApi('GET', '/api/gestion/reports?city=Paris', $owner);
        self::assertSame(422, $this->httpStatus());
        $this->adminApi('GET', '/api/gestion/reports', $owner);
        self::assertSame(200, $this->httpStatus(), 'sans paramètre : aujourd’hui');

        $cashier = $this->cashier($owner, 'awa@caisse.cm', 'Yaoundé');
        foreach (['/api/gestion/reports', '/api/gestion/events'] as $uri) {
            $this->adminApi('GET', $uri, $cashier['token']);
            self::assertSame(403, $this->httpStatus(), $uri);
            $this->adminApi('GET', $uri, $this->sellerToken('Yaoundé'));
            self::assertSame(403, $this->httpStatus(), $uri);
        }
    }
}
