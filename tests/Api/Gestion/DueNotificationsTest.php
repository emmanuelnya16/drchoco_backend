<?php

namespace App\Tests\Api\Gestion;

use App\Entity\PushSubscription;
use App\Tests\AdminReservationTestCase;
use App\Tests\Api\Push\PushSubscriptionTest;
use App\Tests\Fake\RecordingPushTransport;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Application Gestion, phase 4 (21/12/2026) : notifications. Les appareils de la Gestion sont séparés de ceux de
 * l'administration ; rappel quotidien des échéances au gérant et au propriétaire, à partir de 7 h, une fois par jour.
 */
final class DueNotificationsTest extends AdminReservationTestCase
{
    private const OWNER_ADMIN_DEVICE = 'https://fcm.googleapis.com/fcm/send/admin-proprietaire';
    private const OWNER_GESTION_DEVICE = 'https://fcm.googleapis.com/fcm/send/gestion-proprietaire';
    private const MANAGER_GESTION_DEVICE = 'https://fcm.googleapis.com/fcm/send/gestion-gerant';

    protected function setUp(): void
    {
        parent::setUp();
        $connection = $this->em()->getConnection();
        foreach (['gestion_events', 'gestion_payments', 'gestion_installments', 'gestion_debts', 'gestion_contacts', 'gestion_sales'] as $table) {
            $connection->executeStatement("DELETE FROM $table");
        }
        $this->transport()->reset();
        // Lundi 21 décembre 2026, 6 h 30 à Yaoundé
        $this->clock = self::mockTime(new \DateTimeImmutable('2026-12-21T05:30:00Z'));
    }

    private function transport(): RecordingPushTransport
    {
        return static::getContainer()->get('test.push_transport');
    }

    private function subscribe(string $uri, string $token, string $endpoint): void
    {
        $this->client->request('POST', $uri, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(PushSubscriptionTest::subscription($endpoint)));
        self::assertSame(201, $this->httpStatus(), (string) $this->client->getResponse()->getContent());
    }

    /** @param array<string, mixed> $options */
    private function dues(array $options = []): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:gestion:echeances'));
        $tester->execute($options);

        return preg_replace('/\s+/u', ' ', str_replace("\u{202F}", ' ', $tester->getDisplay()));
    }

    /** @return list<array<string, mixed>> */
    private function payloads(string $endpoint): array
    {
        return array_column($this->transport()->sentTo($endpoint), 'payload');
    }

    private function contact(string $token, string $kind, string $name, bool $remind = false, ?string $email = null): string
    {
        $data = $this->adminApi('POST', '/api/gestion/contacts', $token, ['kind' => $kind, 'name' => $name, 'remind' => $remind] + ($email !== null ? ['email' => $email] : []));
        self::assertSame(201, $this->httpStatus(), json_encode($data));

        return $data['contact']['id'];
    }

    /** @param list<array{0: string, 1: int}> $installments */
    private function debt(string $token, string $contactId, string $label, string $takenOn, array $installments): void
    {
        $data = $this->adminApi('POST', "/api/gestion/contacts/$contactId/debts", $token, [
            'label'        => $label,
            'amount'       => array_sum(array_column($installments, 1)),
            'takenOn'      => $takenOn,
            'installments' => array_map(static fn (array $i) => ['dueOn' => $i[0], 'amount' => $i[1]], $installments),
        ]);
        self::assertSame(201, $this->httpStatus(), json_encode($data));
    }

    public function testGestionDevicesNeverReceiveAdminNotificationsAndViceVersa(): void
    {
        $owner = $this->ownerToken();
        $this->subscribe('/api/admin/push/subscribe', $owner, self::OWNER_ADMIN_DEVICE);
        $this->subscribe('/api/gestion/push/subscribe', $owner, self::OWNER_GESTION_DEVICE);
        $apps = $this->em()->getConnection()->fetchAllKeyValue('SELECT endpoint, COALESCE(app, \'\') FROM push_subscriptions WHERE owner_kind = \'admin\' ORDER BY id');
        self::assertSame([self::OWNER_ADMIN_DEVICE => '', self::OWNER_GESTION_DEVICE => PushSubscription::APP_GESTION], $apps);

        // Nouvelle réservation : l'administration est prévenue, pas l'application Gestion
        $client = $this->loginNamed();
        $this->reserve($client, $this->pickup());
        self::assertSame(201, $this->httpStatus());
        static::getContainer()->get(\App\Push\PushSender::class)->sendDue();
        self::assertNotSame([], $this->payloads(self::OWNER_ADMIN_DEVICE));
        self::assertSame([], $this->payloads(self::OWNER_GESTION_DEVICE));

        // Rappel des échéances : la Gestion seulement
        $this->transport()->reset();
        $supplier = $this->contact($owner, 'supplier', 'Ets Kamga Import');
        $this->debt($owner, $supplier, 'Conteneur', '2026-12-01', [['2026-12-21', 350_000]]);
        $this->dues(['--force' => true]);
        self::assertCount(1, $this->payloads(self::OWNER_GESTION_DEVICE));
        self::assertSame([], $this->payloads(self::OWNER_ADMIN_DEVICE));

        // Désabonnement de l'appareil Gestion
        $this->client->request('POST', '/api/gestion/push/unsubscribe', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $owner, 'CONTENT_TYPE' => 'application/json'], json_encode(['endpoint' => self::OWNER_GESTION_DEVICE]));
        self::assertSame(204, $this->httpStatus());
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM push_subscriptions WHERE owner_kind = \'admin\''));
    }

    public function testDailySummaryFromSevenOnceADayToOwnerAndManager(): void
    {
        $owner = $this->ownerToken();
        $manager = $this->tokenFor($this->createAdmin('manager', 'gerant@drchoco.cm'));
        $this->subscribe('/api/gestion/push/subscribe', $owner, self::OWNER_GESTION_DEVICE);
        $this->subscribe('/api/gestion/push/subscribe', $manager, self::MANAGER_GESTION_DEVICE);

        $kamga = $this->contact($owner, 'supplier', 'Ets Kamga Import');
        $mballa = $this->contact($owner, 'supplier', 'Tissus Mballa');
        $ngono = $this->contact($owner, 'partner', 'Boutique Mama Ngono', remind: true, email: 'ngono@example.cm');
        $this->debt($owner, $kamga, 'Conteneur', '2026-11-01', [['2026-12-10', 466_666], ['2026-12-21', 350_000], ['2027-01-21', 400_000]]);
        $this->debt($owner, $mballa, 'Tissus', '2026-12-01', [['2026-12-21', 100_000]]);
        $this->debt($owner, $ngono, '20 robes', '2026-12-15', [['2026-12-22', 150_000]]);
        // Archivée : jamais dans le rappel
        $old = $this->contact($owner, 'supplier', 'Ancien fournisseur');
        $this->debt($owner, $old, 'Vieux stock', '2026-10-01', [['2026-11-01', 90_000]]);
        $this->adminApi('PATCH', "/api/gestion/contacts/$old", $owner, ['active' => false]);
        self::assertSame(200, $this->httpStatus());

        // 6 h 30 : trop tôt
        self::assertStringContainsString('Avant 7 h', $this->dues());
        self::assertSame([], $this->transport()->sent());

        // 7 h 05 : un seul message, sur les deux appareils
        $this->clock->modify('+35 minutes');
        $display = $this->dues();
        self::assertStringContainsString('2 destinataire(s), 2 appareil(s)', $display);
        $owners = $this->payloads(self::OWNER_GESTION_DEVICE);
        self::assertCount(1, $owners);
        self::assertSame($owners, $this->payloads(self::MANAGER_GESTION_DEVICE));
        $message = $owners[0];
        self::assertSame(['gestion.dues', 'Échéances d’aujourd’hui', '/gestion/', 'gestion-echeances'], [$message['type'], $message['title'], $message['url'], $message['tag']]);
        self::assertSame(
            'Aujourd’hui : 450 000 FCFA à payer (2 fournisseurs). En retard : 466 666 FCFA à payer (Ets Kamga Import). Demain : 150 000 FCFA à recevoir (Boutique Mama Ngono).',
            str_replace("\u{202F}", ' ', $message['body']),
        );
        // Rappel à la partenaire : prêt, pas envoyé (aucun moyen d'envoi branché)
        self::assertStringContainsString('1 prêt(s), 0 envoyé(s) (aucun moyen d’envoi branché)', $display);

        // Noté dans l'historique
        $events = $this->adminApi('GET', '/api/gestion/events?limit=1', $owner)['events'];
        self::assertSame('dues.notified', $events[0]['action']);
        self::assertStringStartsWith('Rappel des échéances envoyé sur 2 appareils : Aujourd’hui', str_replace("\u{202F}", ' ', $events[0]['label']));
        self::assertSame('Système', $events[0]['actor']);
        // Rangé avec les fournisseurs et partenaires dans l'historique, pas avec les ventes
        self::assertSame('dues.notified', $this->adminApi('GET', '/api/gestion/events?type=contacts&limit=1', $owner)['events'][0]['action']);
        self::assertNotContains('dues.notified', array_column($this->adminApi('GET', '/api/gestion/events?type=sales', $owner)['events'], 'action'));

        // Passages suivants du même jour : rien
        $this->transport()->reset();
        $this->clock->modify('+1 hour');
        self::assertStringContainsString('Le rappel du 2026-12-21 est déjà parti', $this->dues());
        self::assertSame([], $this->transport()->sent());

        // Le lendemain à 7 h : nouveau rappel (la partenaire passe à « aujourd'hui »)
        $this->clock->modify('+23 hours');
        $this->dues();
        $next = $this->payloads(self::OWNER_GESTION_DEVICE);
        self::assertCount(1, $next);
        self::assertStringStartsWith('Aujourd’hui : 150 000 FCFA à recevoir (Boutique Mama Ngono). En retard : 916 666 FCFA à payer (2 fournisseurs).', str_replace("\u{202F}", ' ', $next[0]['body']));
    }

    public function testNothingDueMeansNoMessageAndDryRunSendsNothing(): void
    {
        $owner = $this->ownerToken();
        $this->subscribe('/api/gestion/push/subscribe', $owner, self::OWNER_GESTION_DEVICE);
        $this->clock->modify('+2 hours');
        $supplier = $this->contact($owner, 'supplier', 'Ets Kamga Import');
        $this->debt($owner, $supplier, 'Conteneur', '2026-12-01', [['2026-12-30', 300_000]]);

        self::assertStringContainsString('Aucune échéance en retard, aujourd’hui ni demain', $this->dues());
        self::assertSame([], $this->transport()->sent());

        $this->debt($owner, $supplier, 'Retouches', '2026-12-01', [['2026-12-22', 20_000]]);
        $display = $this->dues(['--dry-run' => true]);
        self::assertStringContainsString('[essai, rien envoyé] Échéances de demain — Demain : 20 000 FCFA à payer (Ets Kamga Import).', $display);
        // L'essai dit combien d'appareils le recevraient, sans rien mettre en file
        self::assertMatchesRegularExpression('/destinataire\(s\), 1 appareil\(s\)\)/', (string) preg_replace('/\s+/u', ' ', $display));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM push_outbox'));
        self::assertSame([], $this->transport()->sent());
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM gestion_events WHERE action = 'dues.notified'"));
    }

    public function testOnlyTheManagerAndOwnerSubscribeTheGestionApp(): void
    {
        $owner = $this->ownerToken();
        $cashier = $this->adminApi('POST', '/api/gestion/cashiers', $owner, ['name' => 'Awa Caisse', 'email' => 'awa@caisse.cm', 'password' => 'Caisse-Choco-2026']);
        self::assertSame(201, $this->httpStatus());
        $cashierToken = $this->tokenFor($this->em()->find(\App\Entity\Admin::class, (int) $cashier['cashier']['id']));
        foreach ([$cashierToken, $this->sellerToken('Yaoundé')] as $token) {
            $this->client->request('POST', '/api/gestion/push/subscribe', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(PushSubscriptionTest::subscription(self::OWNER_GESTION_DEVICE)));
            self::assertSame(403, $this->httpStatus());
        }
        $this->client->request('POST', '/api/gestion/push/subscribe', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{}');
        self::assertSame(401, $this->httpStatus());
    }
}
