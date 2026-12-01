<?php

namespace App\Tests\Api\Courier;

use App\Entity\Admin;
use App\Tests\AdminReservationTestCase;
use App\Tests\Api\Push\PushSubscriptionTest;
use App\Tests\Fake\RecordingPushTransport;

/**
 * Livreurs (01/12/2026) : comptes par ville créés par les super admins, espace « Mes livraisons » (libres, à moi,
 * livrées), « Je la prends » (une seule fois), « En route », « Livré », « Rendre », notifications, accès fermé au reste
 * de l'administration, position partagée par le client.
 */
final class CourierDeliveriesTest extends AdminReservationTestCase
{
    private const DEVICE_A = 'https://fcm.googleapis.com/fcm/send/livreur-a';
    private const DEVICE_B = 'https://fcm.googleapis.com/fcm/send/livreur-b';
    private const DEVICE_DOUALA = 'https://fcm.googleapis.com/fcm/send/livreur-douala';
    private const DEVICE_OWNER = 'https://fcm.googleapis.com/fcm/send/proprietaire';
    private const DEVICE_CLIENT = 'https://fcm.googleapis.com/fcm/send/client';

    private const HOME = [
        'receptionMode' => 'delivery',
        'city'          => 'Yaoundé',
        'district'      => 'Bastos',
        'landmark'      => 'Face à la boulangerie Calafatas',
        'location'      => ['lat' => 3.8960123456, 'lng' => 11.5091234, 'accuracy' => 18.6],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->transport()->reset();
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

    /** @return list<array<string, mixed>> */
    private function payloads(string $endpoint): array
    {
        return array_column($this->transport()->sentTo($endpoint), 'payload');
    }

    /** @return array{owner: string, a: string, b: string, douala: string, client: string, ref: string} */
    private function readyHomeDelivery(): array
    {
        $owner = $this->ownerToken();
        $tokens = ['owner' => $owner];
        foreach (['a' => ['Awa Livreuse', 'Yaoundé'], 'b' => ['Bruno Livreur', 'Yaoundé'], 'douala' => ['Didier Livreur', 'Douala']] as $key => [$name, $city]) {
            $data = $this->adminApi('POST', '/api/admin/couriers', $owner, ['name' => $name, 'email' => "$key@livreurs.cm", 'password' => 'Livreur-Choco-2026', 'city' => $city]);
            self::assertSame(201, $this->httpStatus(), json_encode($data));
            self::assertSame(['courier', $city], [$data['courier']['role'], $data['courier']['city']]);
            $tokens[$key] = $this->tokenFor($this->em()->find(Admin::class, (int) $data['courier']['id']));
        }
        $this->subscribe('/api/admin/push/subscribe', $tokens['a'], self::DEVICE_A);
        $this->subscribe('/api/admin/push/subscribe', $tokens['b'], self::DEVICE_B);
        $this->subscribe('/api/admin/push/subscribe', $tokens['douala'], self::DEVICE_DOUALA);
        $this->subscribe('/api/admin/push/subscribe', $owner, self::DEVICE_OWNER);

        $client = $this->loginNamed();
        $this->subscribe('/api/push/subscribe', $client, self::DEVICE_CLIENT);
        $data = $this->reserve($client, $this->pickup(override: self::HOME));
        self::assertSame(201, $this->httpStatus(), json_encode($data));
        $ref = $data['ref'];
        $this->uploadProof($client, $ref, $this->file(self::pngWithText('Comment', 'preuve ' . $ref)));
        $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $owner, []);
        $this->transport()->reset();
        $this->packageReady($owner, $ref, [$this->photo()]);
        self::assertSame(200, $this->httpStatus());

        return $tokens + ['client' => $client, 'ref' => $ref];
    }

    public function testCouriersOfTheCityTakeAndDeliver(): void
    {
        ['owner' => $owner, 'a' => $a, 'b' => $b, 'douala' => $douala, 'ref' => $ref] = $this->readyHomeDelivery();

        // Colis prêt : les livreurs de Yaoundé sont prévenus, pas celui de Douala
        foreach ([self::DEVICE_A, self::DEVICE_B] as $device) {
            $sent = $this->payloads($device);
            self::assertSame(['delivery_available', 'Nouvelle livraison 🛵', "$ref · Bastos · Junior Mbarga · colis prêt à la boutique.", "/admin/livraisons/$ref"], [$sent[0]['type'], $sent[0]['title'], $sent[0]['body'], $sent[0]['url']], $device);
        }
        self::assertSame([], $this->payloads(self::DEVICE_DOUALA));

        // Libre pour les deux livreurs de Yaoundé
        $board = $this->api('GET', '/api/courier/deliveries', $a);
        self::assertSame(200, $this->httpStatus(), json_encode($board));
        self::assertSame('Yaoundé', $board['city']);
        self::assertSame([$ref], array_column($board['available'], 'ref'));
        self::assertSame([false, 'Bastos', 'Face à la boulangerie Calafatas', true, 1], [$board['available'][0]['mine'], $board['available'][0]['district'], $board['available'][0]['landmark'], $board['available'][0]['hasLocation'], $board['available'][0]['itemsCount']]);
        self::assertSame([], $this->api('GET', '/api/courier/deliveries', $douala)['available']);

        // Fiche : client, position, articles, photo du colis
        $detail = $this->api('GET', "/api/courier/deliveries/$ref", $a)['delivery'];
        self::assertSame(['+237690000001', 3.896012, 11.509123, 19], [$detail['customerPhone'], $detail['location']['lat'], $detail['location']['lng'], $detail['location']['accuracy']]);
        self::assertSame('https://www.google.com/maps/dir/?api=1&destination=3.896012,11.509123', $detail['location']['directionsUrl']);
        self::assertCount(1, $detail['items']);
        self::assertCount(1, $detail['packagePhotos']);

        // A la prend : B ne peut plus, ni la voir
        $this->transport()->reset();
        $taken = $this->api('POST', "/api/courier/deliveries/$ref/take", $a);
        self::assertSame([200, true], [$this->httpStatus(), $taken['delivery']['mine']]);
        $data = $this->api('POST', "/api/courier/deliveries/$ref/take", $b);
        self::assertSame(404, $this->httpStatus(), json_encode($data));
        self::assertSame([], $this->api('GET', '/api/courier/deliveries', $b)['available']);
        self::assertSame([$ref], array_column($this->api('GET', '/api/courier/deliveries', $a)['mine'], 'ref'));
        self::assertSame(['reservation_update', 'Livraison prise en charge', "$ref · Junior Mbarga · prise par Awa Livreuse (livreur)."], array_values(array_intersect_key($this->payloads(self::DEVICE_OWNER)[0], array_flip(['type', 'title', 'body']))));

        // En route puis livré : le client et l'équipe sont prévenus, au nom du livreur
        $this->transport()->reset();
        $this->api('POST', "/api/courier/deliveries/$ref/start", $a);
        self::assertSame(200, $this->httpStatus());
        $this->api('POST', "/api/courier/deliveries/$ref/delivered", $a);
        self::assertSame(200, $this->httpStatus());
        self::assertSame(['in_delivery', 'delivered'], array_column($this->payloads(self::DEVICE_CLIENT), 'type'));
        self::assertSame(["$ref · Junior Mbarga · le livreur est en route (par Awa Livreuse).", "$ref · Junior Mbarga · livré au client (par Awa Livreuse)."], array_column($this->payloads(self::DEVICE_OWNER), 'body'));
        self::assertSame([], $this->payloads(self::DEVICE_A), 'pas ses propres actions');

        $board = $this->api('GET', '/api/courier/deliveries', $a);
        self::assertSame([[], [$ref]], [array_column($board['mine'], 'ref'), array_column($board['done'], 'ref')]);

        // Fiche de l'administration : livreur et position
        $admin = $this->adminDetail($owner, $ref);
        self::assertSame(['Awa Livreuse', 'delivered'], [$admin['reservation']['courier']['name'], $admin['reservation']['status']]);
        self::assertSame('https://www.google.com/maps/search/?api=1&query=3.896012,11.509123', $admin['reservation']['deliveryLocation']['mapsUrl']);
    }

    public function testAReleasedDeliveryGoesBackToTheOthers(): void
    {
        ['owner' => $owner, 'a' => $a, 'b' => $b, 'ref' => $ref] = $this->readyHomeDelivery();
        $this->api('POST', "/api/courier/deliveries/$ref/take", $a);
        $this->transport()->reset();

        $this->api('POST', "/api/courier/deliveries/$ref/release", $a);
        self::assertSame(200, $this->httpStatus());
        self::assertSame(['delivery_available'], array_column($this->payloads(self::DEVICE_B), 'type'), 'les autres livreurs');
        self::assertSame([], $this->payloads(self::DEVICE_A));
        self::assertSame('Livraison de nouveau libre', $this->payloads(self::DEVICE_OWNER)[0]['title']);

        // B la prend, part, ne peut plus la rendre
        $this->api('POST', "/api/courier/deliveries/$ref/take", $b);
        $this->api('POST', "/api/courier/deliveries/$ref/start", $b);
        $data = $this->api('POST', "/api/courier/deliveries/$ref/release", $b);
        self::assertSame([409, 'DELIVERY_ALREADY_STARTED'], [$this->httpStatus(), $data['code']]);

        // Livreur désactivé avant de partir : ses livraisons redeviennent libres
        $other = $this->reserve($this->loginNamed('+237690000002', 'Paul'), $this->pickup(override: self::HOME + ['phone' => '+237690000002']));
        self::assertSame(201, $this->httpStatus(), json_encode($other));
        $paul = $this->loginNamed('+237690000002', 'Paul');
        $this->uploadProof($paul, $other['ref'], $this->file(self::pngWithText('Comment', 'preuve ' . $other['ref'])));
        $this->adminApi('POST', '/api/admin/reservations/' . $other['ref'] . '/validate-payment', $owner, []);
        $this->packageReady($owner, $other['ref'], [$this->photo()]);
        $this->api('POST', '/api/courier/deliveries/' . $other['ref'] . '/take', $a);
        $aId = $this->api('GET', '/api/courier/deliveries/' . $other['ref'], $a)['delivery']['mine'];
        self::assertTrue($aId);
        $couriers = $this->adminApi('GET', '/api/admin/couriers', $owner)['couriers'];
        $awa = array_values(array_filter($couriers, fn (array $c) => $c['name'] === 'Awa Livreuse'))[0];
        self::assertSame([1, 0], [$awa['openDeliveries'], $awa['deliveredLast30Days']]);
        $this->adminApi('PATCH', '/api/admin/couriers/' . $awa['id'], $owner, ['active' => false]);
        self::assertSame(200, $this->httpStatus());
        self::assertContains($other['ref'], array_column($this->api('GET', '/api/courier/deliveries', $b)['available'], 'ref'));
    }

    public function testCouriersOnlyReachTheirOwnSpace(): void
    {
        ['a' => $a, 'ref' => $ref] = $this->readyHomeDelivery();

        foreach ([['GET', '/api/admin/reservations'], ['GET', "/api/admin/reservations/$ref"], ['GET', '/api/admin/dashboard'], ['GET', '/api/admin/couriers']] as [$method, $uri]) {
            $this->api($method, $uri, $a);
            self::assertSame(403, $this->httpStatus(), "$method $uri");
        }
        $data = $this->api('PATCH', '/api/admin/me', $a, ['name' => 'Awa Ndongo', 'city' => 'Douala']);
        self::assertSame([200, 'Awa Ndongo', 'Yaoundé'], [$this->httpStatus(), $data['admin']['name'], $data['admin']['city']], 'son compte, sans changer de ville');

        $seller = $this->sellerToken('Yaoundé');
        $this->api('GET', '/api/courier/deliveries', $seller);
        self::assertSame(403, $this->httpStatus(), 'un vendeur n’est pas livreur');
    }

    public function testTheSharedLocationIsChecked(): void
    {
        $client = $this->loginNamed();
        $data = $this->reserve($client, $this->pickup(override: ['location' => ['lat' => 'ici', 'lng' => 11.5]] + self::HOME));
        self::assertSame([422, 'Position invalide : partagez-la à nouveau, ou retirez-la.'], [$this->httpStatus(), $data['message']]);

        $data = $this->reserve($client, $this->pickup(override: ['location' => null] + self::HOME));
        self::assertSame(201, $this->httpStatus(), json_encode($data));
    }
}
