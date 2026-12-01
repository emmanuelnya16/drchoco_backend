<?php

namespace App\Tests\Api\Admin;

use App\Entity\Admin;
use App\Entity\Product;
use App\Tests\AdminTestCase;

/**
 * Comptes de l'équipe (01/12/2026) : vendeur supprimé avec ses articles confiés à un autre vendeur ou à la boutique,
 * administrateurs gérés dans Paramètres (GET, POST, PATCH, DELETE /api/admin/admins), « Mon compte » (PATCH /api/admin/me).
 */
final class TeamAccountsTest extends AdminTestCase
{
    private function sellerOf(string $slug): ?int
    {
        $this->em()->clear();
        $product = $this->em()->getRepository(Product::class)->findOneBy(['slug' => $slug]);

        return $product?->getSeller()?->getId();
    }

    public function testADeletedSellerHandsOverItsProducts(): void
    {
        $this->account();
        $leaving = $this->account(Admin::ROLE_SELLER, 'vendeur@drchoco.cm', 'Yaoundé');
        $colleague = $this->account(Admin::ROLE_SELLER, 'collegue@drchoco.cm', 'Yaoundé', '+237690000031');
        $douala = $this->account(Admin::ROLE_SELLER, 'douala@drchoco.cm', 'Douala', '+237690000032');
        $token = $this->adminToken('owner@drchoco.cm');
        $this->mutateProduct('hoodie-barbele-noir', fn (Product $p) => $p->setSeller($this->em()->find(Admin::class, $leaving->getId())));

        // Sans destination : refusé, rien ne bouge
        $data = $this->api('DELETE', '/api/admin/sellers/' . $leaving->getId(), $token);
        self::assertSame([409, 'SELLER_HAS_PRODUCTS', 1], [$this->httpStatus(), $data['code'], $data['details']['productsCount']]);

        // Vendeur d'une autre ville : refusé
        $data = $this->api('DELETE', '/api/admin/sellers/' . $leaving->getId() . '?transferTo=' . $douala->getId(), $token);
        self::assertSame([422, 'Choisissez un autre vendeur actif de la même ville, ou la boutique.'], [$this->httpStatus(), $data['message']]);
        self::assertSame($leaving->getId(), $this->sellerOf('hoodie-barbele-noir'));

        // Collègue de la même ville : il reprend les articles
        $this->api('DELETE', '/api/admin/sellers/' . $leaving->getId() . '?transferTo=' . $colleague->getId(), $token);
        self::assertSame(204, $this->httpStatus());
        self::assertNull($this->reloadAdmin('vendeur@drchoco.cm'));
        self::assertSame($colleague->getId(), $this->sellerOf('hoodie-barbele-noir'));
        self::assertSame(['seller.deleted'], array_column($this->auditRecords('seller.deleted'), 'event'));

        // Puis la boutique (aucun vendeur)
        $this->api('DELETE', '/api/admin/sellers/' . $colleague->getId() . '?transferTo=shop', $token);
        self::assertSame(204, $this->httpStatus());
        self::assertNull($this->sellerOf('hoodie-barbele-noir'));
    }

    public function testAdministratorsAreManagedFromTheSettings(): void
    {
        $this->account();
        $this->account(Admin::ROLE_SELLER, 'vendeur@drchoco.cm', 'Yaoundé');
        $owner = $this->adminToken('owner@drchoco.cm');

        // Création : gérant par défaut, propriétaire possible
        $data = $this->api('POST', '/api/admin/admins', $owner, ['name' => 'Awa Gérante', 'email' => 'Awa@DRChoco.cm', 'phone' => '+237 6 90 00 00 40', 'password' => 'Gerante-Choco-2026']);
        self::assertSame(201, $this->httpStatus(), json_encode($data));
        self::assertSame(['manager', 'awa@drchoco.cm', '+237690000040', true], [$data['admin']['role'], $data['admin']['email'], $data['admin']['phone'], $data['admin']['active']]);
        self::assertArrayNotHasKey('city', $data['admin']);
        $awaId = $data['admin']['id'];

        // Un gérant gère aussi les administrateurs, et peut nommer un propriétaire
        $awa = $this->adminToken('awa@drchoco.cm', 'Gerante-Choco-2026');
        $data = $this->api('POST', '/api/admin/admins', $awa, ['name' => 'Paul Associé', 'email' => 'paul@drchoco.cm', 'password' => 'Associe-Choco-2026', 'role' => 'owner']);
        self::assertSame([201, 'owner'], [$this->httpStatus(), $data['admin']['role']]);
        $paulId = $data['admin']['id'];

        $list = $this->api('GET', '/api/admin/admins', $awa);
        self::assertSame(['owner@drchoco.cm', 'awa@drchoco.cm', 'paul@drchoco.cm'], array_column($list['admins'], 'email'), 'jamais les vendeurs');
        self::assertArrayHasKey('lastLoginAt', $list['admins'][0]);

        // Modifier un autre administrateur : nom, rôle, désactivation (ses sessions sont coupées)
        $data = $this->api('PATCH', "/api/admin/admins/$paulId", $owner, ['name' => 'Paul Mbida', 'role' => 'manager']);
        self::assertSame([200, 'Paul Mbida', 'manager'], [$this->httpStatus(), $data['admin']['name'], $data['admin']['role']]);
        $paul = $this->adminToken('paul@drchoco.cm', 'Associe-Choco-2026');
        $this->api('PATCH', "/api/admin/admins/$paulId", $owner, ['active' => false]);
        self::assertSame(200, $this->httpStatus());
        $this->api('GET', '/api/admin/admins', $paul);
        self::assertSame(401, $this->httpStatus(), 'compte désactivé : déconnecté');

        // Son propre compte : jamais ici (« Mon compte »)
        $ownerId = (string) $this->reloadAdmin('owner@drchoco.cm')->getId();
        foreach ([['PATCH', ['active' => false]], ['DELETE', null]] as [$method, $body]) {
            $data = $this->api($method, "/api/admin/admins/$ownerId", $owner, $body);
            self::assertSame([422, 'Votre propre compte se modifie dans « Mon compte ».'], [$this->httpStatus(), $data['message']], $method);
        }

        // Dernier propriétaire actif : ni rétrogradé, ni désactivé, ni supprimé
        foreach ([['PATCH', ['role' => 'manager']], ['PATCH', ['active' => false]], ['DELETE', null]] as [$method, $body]) {
            $data = $this->api($method, "/api/admin/admins/$ownerId", $awa, $body);
            self::assertSame([409, 'LAST_OWNER'], [$this->httpStatus(), $data['code']], $method . ' ' . json_encode($body));
        }
        self::assertSame(Admin::ROLE_OWNER, $this->reloadAdmin('owner@drchoco.cm')->getRole());

        // Suppression d'un administrateur
        $this->api('DELETE', "/api/admin/admins/$paulId", $awa);
        self::assertSame(204, $this->httpStatus());
        self::assertNull($this->reloadAdmin('paul@drchoco.cm'));

        // Un vendeur n'y a pas accès, et un vendeur n'est jamais un administrateur ici
        $seller = $this->adminToken('vendeur@drchoco.cm');
        $this->api('GET', '/api/admin/admins', $seller);
        self::assertSame(403, $this->httpStatus());
        $sellerId = (string) $this->reloadAdmin('vendeur@drchoco.cm')->getId();
        $this->api('PATCH', "/api/admin/admins/$sellerId", $owner, ['role' => 'owner']);
        self::assertSame(404, $this->httpStatus());
        self::assertSame(Admin::ROLE_SELLER, $this->reloadAdmin('vendeur@drchoco.cm')->getRole());
        self::assertNotNull($awaId);
    }

    public function testEveryoneEditsTheirOwnAccount(): void
    {
        $this->account();
        $this->account(Admin::ROLE_SELLER, 'vendeur@drchoco.cm', 'Yaoundé');
        $seller = $this->adminToken('vendeur@drchoco.cm');

        $data = $this->api('PATCH', '/api/admin/me', $seller, ['name' => 'Junior Vendeur', 'phone' => '+237 6 90 00 00 50', 'role' => 'owner', 'active' => false, 'city' => 'Douala']);
        self::assertSame(200, $this->httpStatus(), json_encode($data));
        self::assertSame(['Junior Vendeur', '+237690000050', 'seller', 'Yaoundé', true], [$data['admin']['name'], $data['admin']['phone'], $data['admin']['role'], $data['admin']['city'], $data['admin']['active']], 'rôle, ville et statut ignorés');

        $data = $this->api('PATCH', '/api/admin/me', $seller, ['email' => 'owner@drchoco.cm']);
        self::assertSame([409, 'DUPLICATE_SELLER'], [$this->httpStatus(), $data['code']]);

        $data = $this->api('PATCH', '/api/admin/me', $this->adminToken('owner@drchoco.cm'), ['email' => 'Proprietaire@DRChoco.cm']);
        self::assertSame([200, 'proprietaire@drchoco.cm'], [$this->httpStatus(), $data['admin']['email']]);
        self::assertSame(200, $this->httpStatus());
        $this->adminToken('proprietaire@drchoco.cm');
    }
}
