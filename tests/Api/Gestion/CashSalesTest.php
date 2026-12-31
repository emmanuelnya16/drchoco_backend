<?php

namespace App\Tests\Api\Gestion;

use App\Entity\Admin;
use App\Entity\RefreshToken;
use App\Gestion\CashierShift;
use App\Tests\AdminReservationTestCase;

/**
 * Application Gestion, phase 1 (21/12/2026) : comptes des caissières, session jusqu'à 4 h du matin, ventes de la caisse
 * (sans doublon, heure corrigée, annulation par la caissière : motif obligatoire après 15 minutes ; l'administration
 * consulte seulement), suggestions de noms, « Vérifier un code ». 31/12/2026 : numéro de vente V-000123, caissière du
 * jour, téléphone du client, « Vérifier » sur toute la plateforme (compte, commandes, achats en boutique).
 */
final class CashSalesTest extends AdminReservationTestCase
{
    private const PASSWORD = 'Caisse-Choco-2026';
    private int $uuid = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em()->getConnection()->executeStatement('DELETE FROM gestion_sales');
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    private function newId(): string
    {
        return sprintf('7f3c1a2e-0000-4000-8000-%012d', ++$this->uuid);
    }

    /** @return array{token: string, id: string, account: Admin} */
    private function cashier(string $owner, string $name = 'Awa Caisse', string $email = 'awa@caisse.cm', ?string $city = null): array
    {
        $body = ['name' => $name, 'email' => $email, 'password' => self::PASSWORD] + ($city !== null ? ['city' => $city] : []);
        $data = $this->adminApi('POST', '/api/gestion/cashiers', $owner, $body);
        self::assertSame(201, $this->httpStatus(), json_encode($data));
        $account = $this->em()->find(Admin::class, (int) $data['cashier']['id']);

        return ['token' => $this->tokenFor($account), 'id' => $data['cashier']['id'], 'account' => $account];
    }

    /** @return array<string, mixed> */
    private function sale(string $token, array $override = []): array
    {
        $now = $this->clock->now();
        $body = $override + [
            'id'            => $this->newId(),
            'soldAt'        => $now->modify('-1 minute')->format(\DATE_ATOM),
            'sentAt'        => $now->format(\DATE_ATOM),
            'paymentMethod' => 'cash',
            'lines'         => [
                ['label' => 'Chemise lin blanche', 'quantity' => 2, 'unitPrice' => 15000],
                ['label' => 'Babouches cuir', 'quantity' => 1, 'unitPrice' => 12000],
            ],
        ];

        return $this->adminApi('POST', '/api/gestion/sales', $token, $body);
    }

    public function testOwnerCreatesACashierWhoLogsInOncePerDayAndOnlyReachesTheTill(): void
    {
        $owner = $this->ownerToken();
        $data = $this->adminApi('POST', '/api/gestion/cashiers', $owner, ['name' => 'Awa Caisse', 'email' => 'awa@caisse.cm', 'phone' => '677112233', 'password' => self::PASSWORD]);
        self::assertSame(201, $this->httpStatus(), json_encode($data));
        self::assertSame(['cashier', 'Yaoundé', true, '+237677112233'], [$data['cashier']['role'], $data['cashier']['city'], $data['cashier']['active'], $data['cashier']['phone']]);
        self::assertSame('cashier.created', $this->auditRecords('cashier.created')[0]['event']);

        // Connexion par le téléphone : session jusqu'au prochain 4 h du matin (heure du Cameroun)
        $this->client->request('POST', '/api/admin/auth/login', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(['identifier' => '677 11 22 33', 'password' => self::PASSWORD]));
        $login = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(200, $this->httpStatus(), json_encode($login));
        self::assertSame('cashier', $login['admin']['role']);
        $session = $this->em()->getRepository(RefreshToken::class)->findOneBy(['userType' => RefreshToken::TYPE_ADMIN, 'userId' => (int) $data['cashier']['id']]);
        self::assertEquals(CashierShift::sessionEnd($this->clock->now()), $session->getSessionExpiresAt());
        $token = $login['accessToken'];

        // Son compte oui ; le reste de l'administration et les comptes des caissières non
        $this->adminApi('PATCH', '/api/admin/me', $token, ['name' => 'Awa Caisse']);
        self::assertSame(200, $this->httpStatus());
        foreach (['/api/admin/dashboard', '/api/admin/reservations', '/api/gestion/cashiers'] as $uri) {
            $this->adminApi('GET', $uri, $token);
            self::assertSame(403, $this->httpStatus(), $uri);
        }
        $this->adminApi('GET', '/api/gestion/sales', $token);
        self::assertSame(200, $this->httpStatus());

        // Vendeur, livreur et client : pas de caisse
        $this->adminApi('GET', '/api/gestion/sales', $this->sellerToken('Yaoundé'));
        self::assertSame(403, $this->httpStatus());
        $courier = $this->createAdmin(Admin::ROLE_COURIER, 'livreur@drchoco.cm', 'Yaoundé');
        $this->adminApi('GET', '/api/gestion/sales', $this->tokenFor($courier));
        self::assertSame(403, $this->httpStatus());
        $this->adminApi('GET', '/api/gestion/sales', $this->loginNamed());
        self::assertSame(403, $this->httpStatus());

        // Désactivée : plus rien ne passe
        $this->adminApi('PATCH', '/api/gestion/cashiers/' . $data['cashier']['id'], $owner, ['active' => false]);
        self::assertSame(200, $this->httpStatus());
        $this->adminApi('GET', '/api/gestion/sales', $token);
        self::assertSame(401, $this->httpStatus());

        $list = $this->adminApi('GET', '/api/gestion/cashiers', $owner);
        self::assertSame([['Awa Caisse', false]], array_map(fn (array $c) => [$c['name'], $c['active']], $list['cashiers']));
    }

    public function testTheSessionEndsAtFourInTheMorning(): void
    {
        $at = fn (string $local) => CashierShift::sessionEnd(new \DateTimeImmutable($local, new \DateTimeZone('Africa/Douala')))->format('Y-m-d H:i');
        self::assertSame('2026-12-22 03:00', $at('2026-12-21 08:10'), 'connectée le matin : jusqu’au lendemain 4 h');
        self::assertSame('2026-12-22 03:00', $at('2026-12-21 23:30'));
        self::assertSame('2026-12-22 03:00', $at('2026-12-22 01:30'), '2 h 30 avant 4 h : même nuit');
        self::assertSame('2026-12-23 03:00', $at('2026-12-22 03:00'), 'moins de 2 h avant 4 h : nuit suivante');
    }

    public function testASaleIsRecordedOnceAndListedForTheDay(): void
    {
        $owner = $this->ownerToken();
        $awa = $this->cashier($owner);
        $ben = $this->cashier($owner, 'Ben Caisse', 'ben@caisse.cm');
        $id = $this->newId();

        $data = $this->sale($awa['token'], ['id' => strtoupper($id), 'paymentMethod' => 'orange']);
        self::assertSame(201, $this->httpStatus(), json_encode($data));
        self::assertSame([$id, 42000, 3, 'orange', 'Awa Caisse', 'Yaoundé', true], [$data['sale']['id'], $data['sale']['total'], $data['sale']['itemsCount'], $data['sale']['paymentMethod'], $data['sale']['cashier']['name'], $data['sale']['shopCity'], $data['sale']['canCancel']]);
        self::assertSame([['Chemise lin blanche', 2, 15000, 30000], ['Babouches cuir', 1, 12000, 12000]], array_map('array_values', $data['sale']['lines']));
        self::assertSame(['V-000001', null, null], [$data['sale']['number'], $data['sale']['operatorName'], $data['sale']['customerPhone']]);

        // Même vente renvoyée (réponse perdue) : rendue telle quelle, même numéro, jamais comptée deux fois
        $again = $this->sale($awa['token'], ['id' => $id, 'paymentMethod' => 'orange']);
        self::assertSame([200, $id, 'V-000001'], [$this->httpStatus(), $again['sale']['id'], $again['sale']['number']]);
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM gestion_sales'));
        $this->sale($ben['token'], ['id' => $id]);
        self::assertSame(409, $this->httpStatus());

        $benSale = $this->sale($ben['token'], ['paymentMethod' => 'cash', 'lines' => [['label' => 'Jean slim', 'quantity' => 1, 'unitPrice' => 9000]]]);
        self::assertSame([201, 'V-000002'], [$this->httpStatus(), $benSale['sale']['number']]);

        // Caissière : ses ventes seulement, jour par jour (filtre de caissière ignoré) ; administrateur : toutes, avec les totaux
        $mine = $this->adminApi('GET', '/api/gestion/sales?cashierId=' . $ben['id'], $awa['token']);
        self::assertSame([[$id], 42000], [array_column($mine['sales'], 'id'), $mine['summary']['total']]);
        self::assertNotNull($mine['sales'][0]['reasonRequiredFrom']);
        self::assertSame([], $this->adminApi('GET', '/api/gestion/sales?date=2020-01-01', $awa['token'])['sales']);
        $all = $this->adminApi('GET', '/api/gestion/sales', $owner);
        self::assertSame(200, $this->httpStatus(), json_encode($all));
        self::assertSame([2, 51000, 4], [$all['summary']['count'], $all['summary']['total'], $all['summary']['itemsCount']]);
        self::assertSame(['cash' => 9000, 'orange' => 42000, 'mtn' => 0], $all['summary']['byPayment']);
        self::assertSame([['Awa Caisse', 1, 42000], ['Ben Caisse', 1, 9000]], array_map(fn (array $c) => [$c['name'], $c['count'], $c['total']], $all['summary']['byCashier']));
        $onlyBen = $this->adminApi('GET', '/api/gestion/sales?cashierId=' . $ben['id'], $owner);
        self::assertSame(9000, $onlyBen['summary']['total']);
        self::assertSame([], $this->adminApi('GET', '/api/gestion/sales?date=2020-01-01', $owner)['sales']);
        $this->adminApi('GET', '/api/gestion/sales?date=2026-13-01', $owner);
        self::assertSame(422, $this->httpStatus());
    }

    public function testInvalidSalesAreRefused(): void
    {
        $owner = $this->ownerToken();
        $awa = $this->cashier($owner);

        $cases = [
            'lines'               => ['lines' => []],
            'lines.0.quantity'    => ['lines' => [['label' => 'Chemise', 'quantity' => 0, 'unitPrice' => 1000]]],
            'lines.0.unitPrice'   => ['lines' => [['label' => 'Chemise', 'quantity' => 1]]],
            'lines.0.label'       => ['lines' => [['label' => '   ', 'quantity' => 1, 'unitPrice' => 1000]]],
            'paymentMethod'       => ['paymentMethod' => 'carte'],
            'id'                  => ['id' => 'pas-un-uuid'],
            'soldAt'              => ['soldAt' => 'hier'],
        ];
        foreach ($cases as $field => $override) {
            $data = $this->sale($awa['token'], $override);
            self::assertSame(422, $this->httpStatus(), $field . ' ' . json_encode($data));
            self::assertArrayHasKey($field, $data['details']['fields'] ?? $data['details'] ?? [], $field . ' ' . json_encode($data));
        }
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM gestion_sales'));

        // Un administrateur consulte la caisse, il n'y vend pas
        $this->sale($owner);
        self::assertSame(403, $this->httpStatus());
    }

    public function testTheTimeOfAWrongDeviceClockIsCorrected(): void
    {
        $awa = $this->cashier($this->ownerToken());
        $now = $this->clock->now();

        // Appareil en avance de 3 h : vente faite il y a 10 minutes
        $ahead = $this->sale($awa['token'], ['soldAt' => $now->modify('+3 hours -10 minutes')->format(\DATE_ATOM), 'sentAt' => $now->modify('+3 hours')->format(\DATE_ATOM)]);
        self::assertSame(201, $this->httpStatus(), json_encode($ahead));
        self::assertSame($now->modify('-10 minutes')->getTimestamp(), (new \DateTimeImmutable($ahead['sale']['soldAt']))->getTimestamp());
        self::assertTrue($ahead['sale']['clockWasWrong']);

        // Appareil en retard de 2 jours, vente hors connexion il y a 5 minutes
        $behind = $this->sale($awa['token'], ['soldAt' => $now->modify('-2 days -5 minutes')->format(\DATE_ATOM), 'sentAt' => $now->modify('-2 days')->format(\DATE_ATOM)]);
        self::assertSame($now->modify('-5 minutes')->getTimestamp(), (new \DateTimeImmutable($behind['sale']['soldAt']))->getTimestamp());

        // Horloge juste, vente hors connexion de la veille : heure gardée
        $yesterday = $this->sale($awa['token'], ['soldAt' => $now->modify('-1 day')->format(\DATE_ATOM)]);
        self::assertSame($now->modify('-1 day')->getTimestamp(), (new \DateTimeImmutable($yesterday['sale']['soldAt']))->getTimestamp());
        self::assertFalse($yesterday['sale']['clockWasWrong']);
    }

    public function testTheCashierCancelsWithAReasonAfterFifteenMinutesAndTheAdministrationOnlyReads(): void
    {
        $owner = $this->ownerToken();
        $awa = $this->cashier($owner);
        $ben = $this->cashier($owner, 'Ben Caisse', 'ben@caisse.cm');

        // Dans les 15 minutes : sans motif ; un motif donné doit faire 3 caractères au moins
        $first = $this->sale($awa['token'])['sale'];
        $this->adminApi('POST', "/api/gestion/sales/{$first['id']}/cancel", $awa['token'], ['reason' => 'x']);
        self::assertSame(422, $this->httpStatus());
        $this->adminApi('POST', "/api/gestion/sales/{$first['id']}/cancel", $ben['token'], []);
        self::assertSame(404, $this->httpStatus(), 'pas les ventes des autres');
        $cancelled = $this->adminApi('POST', "/api/gestion/sales/{$first['id']}/cancel", $awa['token'], []);
        self::assertSame(200, $this->httpStatus(), json_encode($cancelled));
        self::assertSame([null, 'Awa Caisse', false, null], [$cancelled['sale']['cancelled']['reason'], $cancelled['sale']['cancelled']['by'], $cancelled['sale']['canCancel'], $cancelled['sale']['reasonRequiredFrom']]);
        $this->adminApi('POST', "/api/gestion/sales/{$first['id']}/cancel", $awa['token'], ['reason' => 'Erreur de prix']);
        self::assertSame(409, $this->httpStatus());
        self::assertSame('gestion.sale_cancelled', $this->auditRecords('gestion.sale_cancelled')[0]['event']);
        self::assertStringContainsString('sans motif, dans les 15 minutes', (string) $this->em()->getConnection()->fetchOne("SELECT label FROM gestion_events WHERE action = 'sale.cancelled'"));

        // Plus de 15 minutes après : toujours possible, motif obligatoire
        $second = $this->sale($awa['token'])['sale'];
        $kept = $this->sale($awa['token'])['sale'];
        $this->clock->sleep(15 * 60);
        $late = $this->adminApi('POST', "/api/gestion/sales/{$second['id']}/cancel", $awa['token'], ['reason' => '  ']);
        self::assertSame(422, $this->httpStatus(), json_encode($late));
        self::assertStringContainsString('Après 15 minutes', $late['details']['reason']);
        $late = $this->adminApi('POST', "/api/gestion/sales/{$second['id']}/cancel", $awa['token'], ['reason' => 'Client parti']);
        self::assertSame([200, 'Client parti'], [$this->httpStatus(), $late['sale']['cancelled']['reason']]);

        // L'administration consulte : elle n'annule pas
        $this->adminApi('POST', "/api/gestion/sales/{$kept['id']}/cancel", $owner, ['reason' => 'Client parti']);
        self::assertSame(403, $this->httpStatus());
        $seen = array_column($this->adminApi('GET', '/api/gestion/sales', $owner)['sales'], null, 'id');
        self::assertSame([false, null], [$seen[$kept['id']]['canCancel'], $seen[$kept['id']]['reasonRequiredFrom']]);

        // Annulée sur l'appareil avant l'envoi : gardée, annulée ; motif obligatoire au-delà de 15 minutes après la vente
        $now = $this->clock->now();
        $offline = $this->sale($awa['token'], ['soldAt' => $now->modify('-30 minutes')->format(\DATE_ATOM), 'cancelled' => ['at' => $now->modify('-25 minutes')->format(\DATE_ATOM)]]);
        self::assertSame(201, $this->httpStatus(), json_encode($offline));
        self::assertNull($offline['sale']['cancelled']['reason']);
        $this->sale($awa['token'], ['soldAt' => $now->modify('-30 minutes')->format(\DATE_ATOM), 'cancelled' => ['at' => $now->format(\DATE_ATOM)]]);
        self::assertSame(422, $this->httpStatus(), 'annulée sur l’appareil plus de 15 minutes après, sans motif');
        $later = $this->sale($awa['token'], ['soldAt' => $now->modify('-30 minutes')->format(\DATE_ATOM), 'cancelled' => ['at' => $now->format(\DATE_ATOM), 'reason' => 'Doublon']]);
        self::assertSame([201, 'Doublon'], [$this->httpStatus(), $later['sale']['cancelled']['reason']]);

        // Déjà reçue, annulée sur l'appareil avant la réponse : l'annulation est appliquée au renvoi
        $id = $this->newId();
        $this->sale($awa['token'], ['id' => $id]);
        $resent = $this->sale($awa['token'], ['id' => $id, 'cancelled' => ['at' => $now->format(\DATE_ATOM), 'reason' => 'Erreur de saisie']]);
        self::assertSame([200, 'Erreur de saisie'], [$this->httpStatus(), $resent['sale']['cancelled']['reason']]);

        $summary = $this->adminApi('GET', '/api/gestion/sales', $owner)['summary'];
        self::assertSame([1, 5, 42000], [$summary['count'], $summary['cancelledCount'], $summary['total']]);
    }

    public function testArticleSuggestionsComeFromPreviousSalesOfTheShop(): void
    {
        $owner = $this->ownerToken();
        $awa = $this->cashier($owner);
        $didi = $this->cashier($owner, 'Didi Caisse', 'didi@caisse.cm', 'Douala');

        $this->sale($awa['token'], ['lines' => [['label' => 'chemise LIN  blanche', 'quantity' => 1, 'unitPrice' => 14000]]]);
        $this->clock->sleep(60);
        $this->sale($awa['token'], ['lines' => [['label' => 'Chemise lin blanche', 'quantity' => 2, 'unitPrice' => 15000], ['label' => 'Jean slim', 'quantity' => 1, 'unitPrice' => 9000]]]);
        $cancelled = $this->sale($awa['token'], ['lines' => [['label' => 'Ceinture', 'quantity' => 9, 'unitPrice' => 3000]]])['sale'];
        $this->adminApi('POST', "/api/gestion/sales/{$cancelled['id']}/cancel", $awa['token'], ['reason' => 'Erreur']);
        $this->sale($didi['token'], ['lines' => [['label' => 'Sac Douala', 'quantity' => 1, 'unitPrice' => 20000]]]);

        $all = $this->adminApi('GET', '/api/gestion/articles', $awa['token']);
        self::assertSame([['Chemise lin blanche', 3, 15000], ['Jean slim', 1, 9000]], array_map('array_values', $all['articles']));
        $chem = $this->adminApi('GET', '/api/gestion/articles?q=CHÉM', $awa['token']);
        self::assertSame(['Chemise lin blanche'], array_column($chem['articles'], 'label'));
        self::assertSame(['Sac Douala'], array_column($this->adminApi('GET', '/api/gestion/articles', $didi['token'])['articles'], 'label'));
        self::assertCount(3, $this->adminApi('GET', '/api/gestion/articles', $owner)['articles']);
    }

    public function testTheCashierOfTheDayTheCustomerPhoneAndTheSaleNumberAreKept(): void
    {
        $owner = $this->ownerToken();
        $awa = $this->cashier($owner);
        $didi = $this->cashier($owner, 'Didi Caisse', 'didi@caisse.cm', 'Douala');
        $this->loginNamed(); // compte DR Choco de Junior Mbarga, +237690000001

        $first = $this->sale($awa['token'], ['operatorName' => '  Aïcha  ', 'customerPhone' => '690 00 00 01']);
        self::assertSame(201, $this->httpStatus(), json_encode($first));
        self::assertSame(['V-000001', 'Aïcha', '+237690000001', 'Awa Caisse'], [$first['sale']['number'], $first['sale']['operatorName'], $first['sale']['customerPhone'], $first['sale']['cashier']['name']]);
        $this->sale($awa['token'], ['operatorName' => 'Mireille', 'lines' => [['label' => 'Jean slim', 'quantity' => 1, 'unitPrice' => 9000]]]);
        $this->sale($awa['token'], ['operatorName' => 'aïcha', 'lines' => [['label' => 'Ceinture', 'quantity' => 1, 'unitPrice' => 5000]]]);
        $old = $this->sale($didi['token'], ['lines' => [['label' => 'Robe', 'quantity' => 1, 'unitPrice' => 3000]]]);
        self::assertSame(['V-000004', null, null], [$old['sale']['number'], $old['sale']['operatorName'], $old['sale']['customerPhone']], 'ancienne application : ni caissière du jour ni téléphone');

        foreach (['operatorName' => ['operatorName' => 'A'], 'customerPhone' => ['customerPhone' => '12345']] as $field => $override) {
            $data = $this->sale($awa['token'], $override);
            self::assertSame(422, $this->httpStatus(), $field . ' ' . json_encode($data));
            self::assertArrayHasKey($field, $data['details']['fields'] ?? $data['details'] ?? [], $field . ' ' . json_encode($data));
        }
        self::assertSame(4, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM gestion_sales'), 'ventes refusées : aucun numéro pris');

        // « Par caissière » : par caissière du jour (sans tenir compte des majuscules), sinon par compte
        $expected = [['Aïcha', 'Awa Caisse', 2, 47000], ['Mireille', 'Awa Caisse', 1, 9000], ['Didi Caisse', 'Didi Caisse', 1, 3000]];
        $summary = $this->adminApi('GET', '/api/gestion/sales', $owner)['summary']['byCashier'];
        self::assertSame($expected, array_map(fn (array $c) => [$c['name'], $c['account'], $c['count'], $c['total']], $summary));
        $report = $this->adminApi('GET', '/api/gestion/reports?period=day', $owner);
        self::assertSame(200, $this->httpStatus(), json_encode($report));
        self::assertSame($expected, array_map(fn (array $c) => [$c['name'], $c['account'], $c['count'], $c['total']], $report['sales']['byCashier']));

        // « Vérifier » : par le numéro de vente (avec ou sans « V- » et zéros), sur toute la plateforme
        $byNumber = $this->adminApi('GET', '/api/gestion/verify?code=V-000004', $awa['token']);
        self::assertSame(200, $this->httpStatus(), json_encode($byNumber));
        self::assertSame([['sale'], ['V-000004'], 'Douala', 'Didi Caisse', [['label' => 'Robe', 'quantity' => 1]]], [$byNumber['kinds'], array_column($byNumber['sales'], 'number'), $byNumber['sales'][0]['shopCity'], $byNumber['sales'][0]['seller'], $byNumber['sales'][0]['lines']]);
        self::assertSame(['V-000002'], array_column($this->adminApi('GET', '/api/gestion/verify?code=v2', $didi['token'])['sales'], 'number'));
        $bare = $this->adminApi('GET', '/api/gestion/verify?code=001', $didi['token']);
        self::assertSame([['ref', 'sale'], ['V-000001']], [$bare['kinds'], array_column($bare['sales'], 'number')], 'un numéro seul : commande et vente');

        // … et par le téléphone du client : compte DR Choco et achats en boutique, téléphone masqué
        $byPhone = $this->adminApi('GET', '/api/gestion/verify?code=' . urlencode('+237 690 00 00 01'), $didi['token']);
        self::assertSame(['Junior M.', 0, ['V-000001'], ['phone'], 'Aïcha', '+2376****0001'], [$byPhone['account']['name'], $byPhone['account']['ordersCount'], array_column($byPhone['sales'], 'number'), $byPhone['sales'][0]['matchedBy'], $byPhone['sales'][0]['seller'], $byPhone['sales'][0]['customerPhone']]);

        // Compte d'un client à la caisse : « Client inscrit : Junior M. »
        $customer = $this->adminApi('GET', '/api/gestion/customers?phone=' . urlencode('6 90 00 00 01'), $awa['token']);
        self::assertSame(200, $this->httpStatus(), json_encode($customer));
        self::assertSame(['+237690000001', 'Junior M.', true], [$customer['phone'], $customer['account']['name'], $customer['account']['active']]);
        self::assertNull($this->adminApi('GET', '/api/gestion/customers?phone=699999999', $awa['token'])['account']);
        self::assertSame(200, $this->httpStatus());
        $this->adminApi('GET', '/api/gestion/customers?phone=12', $awa['token']);
        self::assertSame(422, $this->httpStatus());
        $this->adminApi('GET', '/api/gestion/customers?phone=699999999', $owner);
        self::assertSame(200, $this->httpStatus(), 'l’administration consulte aussi');
    }

    public function testVerifyingACodeShowsTheReservationWithoutChangingIt(): void
    {
        $owner = $this->ownerToken();
        $awa = $this->cashier($owner);
        $didi = $this->cashier($owner, 'Didi Caisse', 'didi@caisse.cm', 'Douala');
        $client = $this->loginNamed();
        $ref = $this->reserve($client, $this->pickup())['ref'];
        $this->uploadProof($client, $ref, $this->file(self::pngWithText('Comment', 'preuve ' . $ref)), ['operator' => 'orange', 'payerPhone' => '670000002', 'transactionId' => 'CO261221.1010.B09996']);
        self::assertSame(201, $this->httpStatus());

        $found = $this->adminApi('GET', '/api/gestion/verify?code=' . urlencode('b09996'), $awa['token']);
        self::assertSame(200, $this->httpStatus(), json_encode($found));
        self::assertSame(['transaction'], $found['kinds']);
        self::assertSame([$ref, 'pending', 'Preuve reçue, en attente de validation', 'Junior M.'], [$found['results'][0]['ref'], $found['results'][0]['payment'], $found['results'][0]['statusLabel'], $found['results'][0]['customer']]);
        self::assertSame(['orange', 'B09996', true], [$found['results'][0]['proofs'][0]['operator'], $found['results'][0]['proofs'][0]['transactionEnd'], $found['results'][0]['proofs'][0]['matches']]);
        self::assertArrayNotHasKey('url', $found['results'][0]['proofs'][0], 'jamais la capture');
        self::assertStringNotContainsString('690000001', json_encode($found), 'téléphone masqué');

        // Par la référence (même sans « RES- » ni zéros) et par le téléphone du payeur
        $number = (int) substr($ref, 4);
        self::assertSame([$ref], array_column($this->adminApi('GET', '/api/gestion/verify?code=' . $ref, $awa['token'])['results'], 'ref'));
        self::assertSame([$ref], array_column($this->adminApi('GET', '/api/gestion/verify?code=res' . $number, $awa['token'])['results'], 'ref'));
        self::assertSame([$ref], array_column($this->adminApi('GET', '/api/gestion/verify?code=' . urlencode('670 00 00 02'), $awa['token'])['results'], 'ref'));
        self::assertSame([], $this->adminApi('GET', '/api/gestion/verify?code=Z99999', $awa['token'])['results']);

        // Toute la plateforme : une caissière de Douala voit aussi les commandes de Yaoundé, comme l'administrateur
        self::assertSame([$ref], array_column($this->adminApi('GET', '/api/gestion/verify?code=B09996', $didi['token'])['results'], 'ref'));
        self::assertCount(1, $this->adminApi('GET', '/api/gestion/verify?code=B09996', $owner)['results']);

        // Par le téléphone du client : son compte DR Choco et ses commandes (celle-ci passée avec son compte)
        $byPhone = $this->adminApi('GET', '/api/gestion/verify?code=' . urlencode('690 00 00 01'), $didi['token']);
        self::assertSame([['phone'], 'Junior M.', '+2376****0001', true, 1], [$byPhone['kinds'], $byPhone['account']['name'], $byPhone['account']['phone'], $byPhone['account']['active'], $byPhone['account']['ordersCount']]);
        self::assertSame([[$ref], []], [array_column($byPhone['results'], 'ref'), $byPhone['sales']]);
        $nobody = $this->adminApi('GET', '/api/gestion/verify?code=699999999', $didi['token']);
        self::assertSame([null, [], []], [$nobody['account'], $nobody['results'], $nobody['sales']]);

        // Rien n'a changé ; validé par l'administrateur : « Paiement validé »
        self::assertSame('pending_validation', $this->adminDetail($owner, $ref)['reservation']['status']);
        $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $owner, []);
        self::assertSame('validated', $this->adminApi('GET', '/api/gestion/verify?code=B09996', $awa['token'])['results'][0]['payment']);

        $this->adminApi('GET', '/api/gestion/verify?code=ab', $awa['token']);
        self::assertSame(422, $this->httpStatus());
        for ($i = 0; $i < 30; ++$i) {
            $this->adminApi('GET', '/api/gestion/verify?code=Z99999', $didi['token']);
        }
        self::assertSame(429, $this->httpStatus(), '30 recherches par minute');
    }
}
