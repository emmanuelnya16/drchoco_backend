<?php

namespace App\Tests\Api\Gestion;

use App\Entity\Admin;
use App\Tests\AdminReservationTestCase;
use App\Tests\Api\Push\PushSubscriptionTest;
use App\Tests\Fake\RecordingPushTransport;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Espace fournisseurs et partenaires (01/01/2027) : la caissière ouvre l'accès depuis la fiche ; le fournisseur se
 * connecte comme un client (téléphone + code WhatsApp), confirme ou conteste marchandises et versements ; « J'ai reçu »
 * crée le reçu de versement. Une boutique partenaire envoie ses versements avec la preuve, la caissière les vérifie.
 */
final class ContactPortalTest extends AdminReservationTestCase
{
    private const SUPPLIER_PHONE = '+237691234567';
    private const PARTNER_PHONE = '+237677889900';
    private const SUPPLIER_DEVICE = 'https://fcm.googleapis.com/fcm/send/fournisseur';
    private const CASHIER_DEVICE = 'https://fcm.googleapis.com/fcm/send/gestion-caisse';
    private const OWNER_DEVICE = 'https://fcm.googleapis.com/fcm/send/admin-proprio';

    protected function setUp(): void
    {
        parent::setUp();
        $connection = $this->em()->getConnection();
        foreach (['gestion_events', 'gestion_payments', 'gestion_installments', 'gestion_debts', 'gestion_contacts', 'gestion_sales'] as $table) {
            $connection->executeStatement("DELETE FROM $table");
        }
        $this->transport()->reset();
        // Vendredi 1er janvier 2027, 10 h à Yaoundé
        $this->clock = self::mockTime(new \DateTimeImmutable('2027-01-01T09:00:00Z'));
    }

    private function transport(): RecordingPushTransport
    {
        return static::getContainer()->get('test.push_transport');
    }

    private function cashierToken(): string
    {
        return $this->tokenFor($this->createAdmin(Admin::ROLE_CASHIER, 'caisse.espace@drchoco.cm', 'Yaoundé'));
    }

    private function day(int $offset = 0): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Africa/Douala'))->modify(sprintf('%+d days', $offset))->format('Y-m-d');
    }

    /** @return array<string, mixed> */
    private function contact(string $token, string $kind, string $name, ?string $phone): array
    {
        $data = $this->adminApi('POST', '/api/gestion/contacts', $token, ['kind' => $kind, 'name' => $name, 'note' => 'Note interne de la caisse'] + ($phone !== null ? ['phone' => $phone] : []));
        self::assertSame(201, $this->httpStatus(), json_encode($data));

        return $data['contact'];
    }

    /** @return array<string, mixed> fiche après l'ouverture */
    private function openPortal(string $token, string $id, ?array $body = null): array
    {
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/portal", $token, $body);
        self::assertSame(200, $this->httpStatus(), json_encode($data));

        return $data['contact'];
    }

    /** @return array<string, mixed> fiche */
    private function debt(string $token, string $id, string $label, int $amount, array $installments = []): array
    {
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/debts", $token, [
            'label'        => $label,
            'amount'       => $amount,
            'takenOn'      => $this->day(),
            'installments' => $installments !== [] ? $installments : [['dueOn' => $this->day(10), 'amount' => $amount]],
        ]);
        self::assertSame(201, $this->httpStatus(), json_encode($data));

        return $data['contact'];
    }

    /** @return array<string, mixed> réponse `{ contact, createdId }` */
    private function payment(string $token, string $id, int $amount, string $method = 'orange', array $extra = []): array
    {
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/payments", $token, ['amount' => $amount, 'paidOn' => $this->day(), 'method' => $method] + $extra);
        self::assertSame(201, $this->httpStatus(), json_encode($data));

        return $data;
    }

    private function subscribe(string $uri, string $token, string $endpoint): void
    {
        $this->client->request('POST', $uri, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(PushSubscriptionTest::subscription($endpoint)));
        self::assertSame(201, $this->httpStatus(), (string) $this->client->getResponse()->getContent());
    }

    /** @return list<array<string, mixed>> */
    private function pushed(string $endpoint): array
    {
        static::getContainer()->get(\App\Push\PushSender::class)->sendDue();

        return array_column($this->transport()->sentTo($endpoint), 'payload');
    }

    /** @return array<string, mixed> */
    private function multipart(string $uri, string $token, array $fields, ?UploadedFile $file): array
    {
        $this->client->request('POST', $uri, $fields, $file !== null ? ['file' => $file] : [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function reminders(array $options = []): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:gestion:echeances'));
        $tester->execute($options);

        return preg_replace('/\s+/u', ' ', str_replace("\u{202F}", ' ', $tester->getDisplay()));
    }

    /** @return list<string> actions de l'historique, du plus ancien au plus récent */
    private function journal(): array
    {
        return $this->em()->getConnection()->fetchFirstColumn('SELECT action FROM gestion_events ORDER BY id');
    }

    public function testSupplierConfirmsMerchandiseAndPaymentAndGetsTheReceipt(): void
    {
        $cashier = $this->cashierToken();
        $owner = $this->ownerToken();
        $supplier = $this->contact($cashier, 'supplier', 'Ets Kamga Import', '6 91 23 45 67');
        self::assertNull($supplier['portal']);

        // Seule la caissière donne l'accès
        $this->adminApi('POST', "/api/gestion/contacts/{$supplier['id']}/portal", $owner);
        self::assertSame(403, $this->httpStatus());
        $bad = $this->adminApi('POST', "/api/gestion/contacts/{$supplier['id']}/portal", $cashier, ['phone' => '+86 138 0013 8000']);
        self::assertSame([422, ['phone']], [$this->httpStatus(), array_keys($bad['details'] ?? [])], json_encode($bad));
        $opened = $this->openPortal($cashier, $supplier['id']);
        self::assertSame(self::SUPPLIER_PHONE, $opened['portal']['phone']);
        self::assertNotNull($opened['portal']['grantedBy']);
        self::assertNotNull($opened['portal']['grantedAt']);

        // Le fournisseur se connecte avec son numéro (compte client)
        $pro = $this->loginNamed(self::SUPPLIER_PHONE, 'Paul', 'Kamga');
        $this->subscribe('/api/push/subscribe', $pro, self::SUPPLIER_DEVICE);
        $this->subscribe('/api/gestion/push/subscribe', $cashier, self::CASHIER_DEVICE);
        $home = $this->getJson('/api/pro', $pro);
        self::assertSame(200, $this->httpStatus(), json_encode($home));
        self::assertSame([['Ets Kamga Import', 'supplier', 0]], array_map(static fn ($c) => [$c['name'], $c['kind'], $c['toAnswer']], $home['contacts']));
        self::assertSame('DR Choco L’Incompris', $home['shop']);

        // Marchandise en 2 échéances : à confirmer par le fournisseur, prévenu sur son téléphone
        $detail = $this->debt($cashier, $supplier['id'], 'Conteneur de janvier', 300_000, [['dueOn' => $this->day(10), 'amount' => 150_000], ['dueOn' => $this->day(40), 'amount' => 150_000]]);
        self::assertSame('pending', $detail['debts'][0]['confirmation']['status']);
        $push = $this->pushed(self::SUPPLIER_DEVICE);
        self::assertCount(1, $push);
        self::assertSame(['pro_update', '/espace-pro/' . $supplier['id'], 'Marchandise à confirmer'], [$push[0]['type'], $push[0]['url'], $push[0]['title']]);

        // Versement de DR Choco : compte tout de suite (« à confirmer »), réponse avec son numéro pour joindre la preuve
        $paid = $this->payment($cashier, $supplier['id'], 100_000, 'orange', ['note' => 'Avance sur le conteneur']);
        $paymentId = $paid['createdId'];
        self::assertSame($paymentId, $paid['contact']['payments'][0]['id']);
        self::assertSame([200_000, true, 'pending', 'shop'], [$paid['contact']['remaining'], $paid['contact']['payments'][0]['counts'], $paid['contact']['payments'][0]['confirmation']['status'], $paid['contact']['payments'][0]['origin']]);
        self::assertSame(['awaitingContact' => 2, 'awaitingAmount' => 100_000, 'toCheck' => 0, 'disputed' => 0], $paid['contact']['confirmations']);

        // Photo de la preuve, par lien signé
        $withProof = $this->multipart("/api/gestion/payments/$paymentId/proof", $cashier, [], $this->photo('recu-orange'));
        self::assertSame(200, $this->httpStatus(), json_encode($withProof));
        $proofUrl = $withProof['contact']['payments'][0]['proofUrl'];
        self::assertStringContainsString("/api/media/private/gestion-proofs/$paymentId?", $proofUrl);
        $this->client->request('GET', $proofUrl);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        $this->client->request('GET', preg_replace('/signature=[0-9a-f]{4}/', 'signature=0000', $proofUrl));
        self::assertSame(403, $this->httpStatus());

        // Vue du fournisseur : ni la note interne, ni le nom de la caissière
        $view = $this->getJson('/api/pro/contacts/' . $supplier['id'], $pro);
        self::assertSame(200, $this->httpStatus(), json_encode($view));
        self::assertArrayNotHasKey('note', $view['contact']);
        self::assertArrayNotHasKey('createdBy', $view['contact']['debts'][0]);
        self::assertSame([2, 100_000, 200_000], [$view['contact']['toAnswer'], $view['contact']['awaitingAmount'], $view['contact']['remaining']]);
        self::assertTrue($view['contact']['debts'][0]['canAnswer']);
        self::assertSame(['Avance sur le conteneur', true], [$view['contact']['payments'][0]['note'], $view['contact']['payments'][0]['canAnswer']]);
        self::assertNotNull($view['contact']['payments'][0]['proofUrl']);

        // Un autre compte ne voit rien
        $stranger = $this->loginNamed('+237655000111', 'Autre', 'Client');
        self::assertSame([], $this->getJson('/api/pro', $stranger)['contacts']);
        $this->getJson('/api/pro/contacts/' . $supplier['id'], $stranger);
        self::assertSame(404, $this->httpStatus());
        $this->adminApi('POST', "/api/pro/payments/$paymentId/confirm", $stranger);
        self::assertSame(404, $this->httpStatus());

        // « C'est exact » sur la marchandise, « J'ai reçu » sur le versement → reçu R-000001
        $debtId = $view['contact']['debts'][0]['id'];
        $this->transport()->reset();
        $afterDebt = $this->adminApi('POST', "/api/pro/debts/$debtId/confirm", $pro);
        self::assertSame(200, $this->httpStatus(), json_encode($afterDebt));
        self::assertSame(['confirmed', false], [$afterDebt['contact']['debts'][0]['confirmation']['status'], $afterDebt['contact']['debts'][0]['canAnswer']]);
        $toCashier = $this->pushed(self::CASHIER_DEVICE);
        self::assertSame(['gestion.pro', '/gestion/fournisseurs/' . $supplier['id'], 'Ets Kamga Import a confirmé'], [$toCashier[0]['type'], $toCashier[0]['url'], $toCashier[0]['title']]);

        $received = $this->adminApi('POST', "/api/pro/payments/$paymentId/confirm", $pro);
        self::assertSame(200, $this->httpStatus(), json_encode($received));
        self::assertSame(['R-000001', 'DR Choco L’Incompris', 'Ets Kamga Import', 'Ets Kamga Import', 100_000, 'Orange Money'], [
            $received['receipt']['number'], $received['receipt']['payer'], $received['receipt']['payee'], $received['receipt']['acknowledgedBy'], $received['receipt']['amount'], $received['receipt']['methodLabel'],
        ]);
        self::assertSame('R-000001', $received['contact']['payments'][0]['receipt']['number']);
        self::assertSame(0, $received['contact']['toAnswer']);
        $this->adminApi('POST', "/api/pro/payments/$paymentId/confirm", $pro);
        self::assertSame(409, $this->httpStatus());

        // Le reçu, des deux côtés ; l'administration le lit aussi
        self::assertSame('R-000001', $this->getJson("/api/pro/payments/$paymentId/receipt", $pro)['receipt']['number']);
        $staffReceipt = $this->adminApi('GET', "/api/gestion/payments/$paymentId/receipt", $owner);
        self::assertSame([200, 'R-000001'], [$this->httpStatus(), $staffReceipt['receipt']['number'] ?? null]);
        $cashierView = $this->adminApi('GET', "/api/gestion/contacts/{$supplier['id']}", $cashier)['contact'];
        self::assertSame(['confirmed', 'Ets Kamga Import'], [$cashierView['payments'][0]['confirmation']['status'], $cashierView['payments'][0]['confirmation']['answeredBy']]);
        self::assertSame(['awaitingContact' => 0, 'awaitingAmount' => 0, 'toCheck' => 0, 'disputed' => 0], $cashierView['confirmations']);

        $journal = $this->journal();
        foreach (['contact.portal_opened', 'payment.proof_added', 'debt.confirmed', 'payment.confirmed'] as $action) {
            self::assertContains($action, $journal);
        }
        self::assertSame('Ets Kamga Import', $this->em()->getConnection()->fetchOne("SELECT actor_name FROM gestion_events WHERE action = 'payment.confirmed'"));
    }

    public function testDisputeAlertsTheCashierAndTheOwnerThenTheCashierAsksAgain(): void
    {
        $cashier = $this->cashierToken();
        $owner = $this->ownerToken();
        $this->subscribe('/api/admin/push/subscribe', $owner, self::OWNER_DEVICE);
        $this->subscribe('/api/gestion/push/subscribe', $cashier, self::CASHIER_DEVICE);
        $supplier = $this->contact($cashier, 'supplier', 'Tissus Ndokoti', '+237 691 234 567');

        // Marchandise enregistrée avant l'ouverture de l'espace : rien à confirmer
        $before = $this->debt($cashier, $supplier['id'], 'Pagnes wax', 80_000);
        self::assertNull($before['debts'][0]['confirmation']);
        $this->openPortal($cashier, $supplier['id']);
        $pro = $this->loginNamed(self::SUPPLIER_PHONE, 'Marie', 'Ndokoti');

        $detail = $this->debt($cashier, $supplier['id'], 'Rouleaux de lin', 120_000);
        $debtId = $detail['debts'][0]['id'];
        $this->adminApi('POST', "/api/pro/debts/$debtId/dispute", $pro, ['note' => 'x']);
        self::assertSame(422, $this->httpStatus());
        $this->transport()->reset();
        $disputed = $this->adminApi('POST', "/api/pro/debts/$debtId/dispute", $pro, ['note' => 'Il manque 2 rouleaux, c’est 100 000.']);
        self::assertSame(200, $this->httpStatus(), json_encode($disputed));
        self::assertSame(['disputed', 'Il manque 2 rouleaux, c’est 100 000.'], [$disputed['contact']['debts'][0]['confirmation']['status'], $disputed['contact']['debts'][0]['confirmation']['note']]);
        self::assertSame('Tissus Ndokoti conteste une marchandise', $this->pushed(self::CASHIER_DEVICE)[0]['title']);
        $toOwner = $this->pushed(self::OWNER_DEVICE);
        self::assertSame(['gestion_alert', '/admin/gestion/fournisseurs/' . $supplier['id']], [$toOwner[0]['type'], $toOwner[0]['url']]);

        // La caisse voit l'alerte (liste, échéances) ; l'administration aussi
        $dues = $this->adminApi('GET', '/api/gestion/dues', $cashier);
        self::assertSame([['debt', $debtId, 120_000, 'Il manque 2 rouleaux, c’est 100 000.']], array_map(static fn ($d) => [$d['type'], $d['id'], $d['amount'], $d['note']], $dues['disputed']));
        self::assertSame(1, $this->adminApi('GET', '/api/gestion/contacts?kind=supplier', $owner)['totals']['disputed']);

        // Redemander la confirmation (la marchandise d'avant l'espace aussi) ; déjà demandée : 409
        $again = $this->adminApi('POST', "/api/gestion/debts/$debtId/resend", $cashier);
        self::assertSame(200, $this->httpStatus(), json_encode($again));
        self::assertSame('pending', $again['contact']['debts'][0]['confirmation']['status']);
        $this->adminApi('POST', "/api/gestion/debts/$debtId/resend", $cashier);
        self::assertSame(409, $this->httpStatus());
        $this->adminApi('POST', "/api/gestion/debts/{$before['debts'][0]['id']}/resend", $cashier);
        self::assertSame(200, $this->httpStatus());
        $this->adminApi('POST', "/api/gestion/debts/$debtId/resend", $owner);
        self::assertSame(403, $this->httpStatus());

        // « Je n'ai pas reçu » un versement : il compte encore (la caisse vérifie, puis redemande ou annule)
        $paid = $this->payment($cashier, $supplier['id'], 50_000, 'mtn');
        $paymentId = $paid['createdId'];
        $this->adminApi('POST', "/api/pro/payments/$paymentId/dispute", $pro, ['note' => 'Rien reçu sur mon MoMo.']);
        self::assertSame(200, $this->httpStatus());
        $cashierView = $this->adminApi('GET', "/api/gestion/contacts/{$supplier['id']}", $cashier)['contact'];
        self::assertSame(['disputed', true, null], [$cashierView['payments'][0]['confirmation']['status'], $cashierView['payments'][0]['counts'], $cashierView['payments'][0]['receipt']]);
        self::assertSame(1, $cashierView['confirmations']['disputed']);
        $this->adminApi('GET', "/api/gestion/payments/$paymentId/receipt", $cashier);
        self::assertSame(404, $this->httpStatus());
        $this->adminApi('POST', "/api/gestion/payments/$paymentId/resend", $cashier);
        self::assertSame(200, $this->httpStatus());
        self::assertContains('payment.resent', $this->journal());
        self::assertContains('debt.disputed', $this->journal());

        // Accès retiré : l'espace disparaît
        $closed = $this->adminApi('DELETE', "/api/gestion/contacts/{$supplier['id']}/portal", $cashier);
        self::assertSame([200, null], [$this->httpStatus(), $closed['contact']['portal']]);
        self::assertSame([], $this->getJson('/api/pro', $pro)['contacts']);
        $this->getJson('/api/pro/contacts/' . $supplier['id'], $pro);
        self::assertSame(404, $this->httpStatus());
    }

    public function testPartnerSendsAPaymentWithProofAndTheCashierChecksIt(): void
    {
        $cashier = $this->cashierToken();
        $this->subscribe('/api/gestion/push/subscribe', $cashier, self::CASHIER_DEVICE);
        $partner = $this->contact($cashier, 'partner', 'Boutique Mvog-Mbi', '677 88 99 00');
        $this->openPortal($cashier, $partner['id']);
        $pro = $this->loginNamed(self::PARTNER_PHONE, 'Sandrine', 'Mvog');
        $detail = $this->debt($cashier, $partner['id'], 'Dépôt de 30 paires', 150_000);
        $this->adminApi('POST', "/api/pro/debts/{$detail['debts'][0]['id']}/confirm", $pro);
        self::assertSame(200, $this->httpStatus());

        // Envoi du partenaire : la preuve est obligatoire ; le versement ne compte qu'une fois vérifié
        $missing = $this->multipart("/api/pro/contacts/{$partner['id']}/payments", $pro, ['amount' => '50000', 'paidOn' => $this->day(), 'method' => 'orange'], null);
        self::assertSame(422, $this->httpStatus(), json_encode($missing));
        $this->transport()->reset();
        $sent = $this->multipart("/api/pro/contacts/{$partner['id']}/payments", $pro, ['amount' => '50000', 'paidOn' => $this->day(), 'method' => 'orange', 'note' => 'Ventes de la semaine'], $this->photo('om-partenaire'));
        self::assertSame(201, $this->httpStatus(), json_encode($sent));
        $firstId = $sent['createdId'];
        self::assertSame([150_000, 1, false, 'contact'], [$sent['contact']['remaining'], $sent['contact']['sentToCheck'], $sent['contact']['payments'][0]['canAnswer'], $sent['contact']['payments'][0]['origin']]);
        self::assertSame('Boutique Mvog-Mbi a envoyé un versement', $this->pushed(self::CASHIER_DEVICE)[0]['title']);
        $this->adminApi('POST', "/api/pro/payments/$firstId/confirm", $pro);
        self::assertSame(409, $this->httpStatus());

        // La caisse le voit à vérifier, avec la photo
        $dues = $this->adminApi('GET', '/api/gestion/dues', $cashier);
        self::assertSame([['payment', $firstId, 50_000, 'Ventes de la semaine']], array_map(static fn ($d) => [$d['type'], $d['id'], $d['amount'], $d['note']], $dues['toConfirm']));
        self::assertSame(1, $this->adminApi('GET', '/api/gestion/contacts?kind=partner', $cashier)['totals']['toCheck']);
        $cashierView = $this->adminApi('GET', "/api/gestion/contacts/{$partner['id']}", $cashier)['contact'];
        self::assertSame([false, 'Boutique Mvog-Mbi'], [$cashierView['payments'][0]['counts'], $cashierView['payments'][0]['createdBy']]);
        self::assertNotNull($cashierView['payments'][0]['proofUrl']);
        $this->multipart("/api/gestion/payments/$firstId/proof", $cashier, [], $this->photo('autre'));
        self::assertSame(409, $this->httpStatus());
        $owner = $this->ownerToken();
        $report = $this->adminApi('GET', '/api/gestion/reports?period=day&date=' . $this->day(), $owner);
        self::assertSame([200, 0, []], [$this->httpStatus(), $report['contacts']['partner']['payments'], array_values(array_filter($report['contacts']['movements']['items'], static fn ($m) => $m['type'] === 'payment'))]);

        // « Reçu » : le reçu part, le reste à payer baisse
        $confirmed = $this->adminApi('POST', "/api/gestion/payments/$firstId/confirm", $cashier);
        self::assertSame(200, $this->httpStatus(), json_encode($confirmed));
        self::assertSame([100_000, 'R-000001', true], [$confirmed['contact']['remaining'], $confirmed['contact']['payments'][0]['receipt']['number'], $confirmed['contact']['payments'][0]['counts']]);
        $receipt = $this->getJson("/api/pro/payments/$firstId/receipt", $pro)['receipt'];
        self::assertSame(['Boutique Mvog-Mbi', 'DR Choco L’Incompris', 'DR Choco L’Incompris'], [$receipt['payer'], $receipt['payee'], $receipt['acknowledgedBy']]);
        $staffReceipt = $this->adminApi('GET', "/api/gestion/payments/$firstId/receipt", $cashier)['receipt'];
        self::assertStringEndsWith('(DR Choco L’Incompris)', $staffReceipt['acknowledgedBy']);

        // « Pas reçu » : le partenaire voit l'explication, rien n'est compté
        $second = $this->multipart("/api/pro/contacts/{$partner['id']}/payments", $pro, ['amount' => '30000', 'paidOn' => $this->day(), 'method' => 'mtn'], $this->photo('momo-partenaire'));
        self::assertSame(201, $this->httpStatus());
        $this->adminApi('POST', "/api/gestion/payments/{$second['createdId']}/reject", $cashier, ['note' => 'ok']);
        self::assertSame(422, $this->httpStatus());
        $this->adminApi('POST', "/api/gestion/payments/{$second['createdId']}/reject", $cashier, ['note' => 'Rien reçu sur le compte MoMo de la boutique.']);
        self::assertSame(200, $this->httpStatus());
        $partnerView = $this->getJson('/api/pro/contacts/' . $partner['id'], $pro)['contact'];
        self::assertSame([100_000, 'disputed', 'Rien reçu sur le compte MoMo de la boutique.', false], [$partnerView['remaining'], $partnerView['payments'][0]['confirmation']['status'], $partnerView['payments'][0]['confirmation']['note'], $partnerView['payments'][0]['counts']]);

        // Versement encaissé à la caisse : reçu tout de suite
        $cash = $this->payment($cashier, $partner['id'], 20_000, 'cash');
        self::assertSame(['R-000002', null, 80_000], [$cash['contact']['payments'][0]['receipt']['number'], $cash['contact']['payments'][0]['confirmation'], $cash['contact']['remaining']]);

        // Un fournisseur n'envoie pas de versement
        $supplier = $this->contact($cashier, 'supplier', 'Ets Kamga Import', '+237 698 765 432');
        $this->openPortal($cashier, $supplier['id']);
        $supplierPro = $this->loginNamed('+237698765432', 'Paul', 'Kamga');
        $this->multipart("/api/pro/contacts/{$supplier['id']}/payments", $supplierPro, ['amount' => '1000', 'paidOn' => $this->day(), 'method' => 'cash'], $this->photo('x'));
        self::assertSame(403, $this->httpStatus());
        // Et le partenaire n'écrit pas sur la fiche d'un autre
        $this->multipart("/api/pro/contacts/{$supplier['id']}/payments", $pro, ['amount' => '1000', 'paidOn' => $this->day(), 'method' => 'cash'], $this->photo('y'));
        self::assertSame(404, $this->httpStatus());
    }

    public function testArchivedContactCannotGetAccess(): void
    {
        $cashier = $this->cashierToken();
        $partner = $this->contact($cashier, 'partner', 'Boutique fermée', '677 11 22 33');
        $this->adminApi('PATCH', "/api/gestion/contacts/{$partner['id']}", $cashier, ['active' => false]);
        self::assertSame(200, $this->httpStatus());
        $this->adminApi('POST', "/api/gestion/contacts/{$partner['id']}/portal", $cashier);
        self::assertSame(409, $this->httpStatus());
        $this->adminApi('DELETE', "/api/gestion/contacts/{$partner['id']}/portal", $cashier);
        self::assertSame(409, $this->httpStatus());
    }

    public function testOneReminderAfterThreeDaysWithoutAnswerBetweenSevenAndTwenty(): void
    {
        $cashier = $this->cashierToken();
        $supplier = $this->contact($cashier, 'supplier', 'Ets Kamga Import', '691234567');
        $this->openPortal($cashier, $supplier['id']);
        $pro = $this->loginNamed(self::SUPPLIER_PHONE, 'Paul', 'Kamga');
        $this->subscribe('/api/push/subscribe', $pro, self::SUPPLIER_DEVICE);
        $this->debt($cashier, $supplier['id'], 'Conteneur', 200_000);
        $this->payment($cashier, $supplier['id'], 40_000, 'bank');
        $this->transport()->reset();

        self::assertStringNotContainsString('Confirmations en attente', $this->reminders());
        self::assertSame([], $this->pushed(self::SUPPLIER_DEVICE));

        // 3 jours plus tard, à 21 h : trop tard dans la soirée
        $this->clock->modify('+3 days +11 hours');
        self::assertStringNotContainsString('Confirmations en attente', $this->reminders());
        // Le lendemain à 8 h : essai à blanc, puis le vrai rappel, une seule fois
        $this->clock->modify('+11 hours');
        self::assertStringContainsString('[essai, rien envoyé] Confirmations en attente depuis 3 jours : 2 élément(s), 1 fournisseur(s) ou partenaire(s).', $this->reminders(['--dry-run' => true]));
        self::assertSame([], $this->pushed(self::SUPPLIER_DEVICE));
        self::assertStringContainsString('Confirmations en attente depuis 3 jours : 2 élément(s), 1 fournisseur(s) ou partenaire(s), rappel envoyé (1 appareil(s)', $this->reminders());
        $push = $this->transport()->sentTo(self::SUPPLIER_DEVICE);
        self::assertCount(1, $push);
        self::assertSame(['pro_update', '2 confirmations attendues par DR Choco'], [$push[0]['payload']['type'], $push[0]['payload']['title']]);
        self::assertStringContainsString('Marchandise « Conteneur »', $push[0]['payload']['body']);

        $this->clock->modify('+1 hour');
        self::assertStringNotContainsString('Confirmations en attente', $this->reminders());
        self::assertCount(1, $this->pushed(self::SUPPLIER_DEVICE));
        self::assertContains('contact.confirm_reminded', $this->journal());
        self::assertNotNull($this->adminApi('GET', "/api/gestion/contacts/{$supplier['id']}", $cashier)['contact']['debts'][0]['confirmation']['remindedAt']);
    }
}
