<?php

namespace App\Tests\Api\Gestion;

use App\Entity\Admin;
use App\Tests\AdminReservationTestCase;

/**
 * Application Gestion, phase 2 (21/12/2026) : fournisseurs et boutiques partenaires — fiches, marchandises payables en
 * plusieurs échéances, versements (de la plus ancienne marchandise à la plus récente), retards, annulations, historique.
 */
final class SuppliersPartnersTest extends AdminReservationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $connection = $this->em()->getConnection();
        foreach (['gestion_events', 'gestion_payments', 'gestion_installments', 'gestion_debts', 'gestion_contacts', 'gestion_sales'] as $table) {
            $connection->executeStatement("DELETE FROM $table");
        }
    }

    private function day(int $offset = 0): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Africa/Douala'))->modify(sprintf('%+d days', $offset))->format('Y-m-d');
    }

    /** @return array<string, mixed> */
    private function supplier(string $token, string $name = 'Ets Kamga Import'): array
    {
        $data = $this->adminApi('POST', '/api/gestion/contacts', $token, ['kind' => 'supplier', 'name' => $name, 'phone' => '+86 138 0013 8000', 'email' => 'Ventes@Kamga.CM', 'note' => 'Conteneur de décembre', 'remind' => true]);
        self::assertSame(201, $this->httpStatus(), json_encode($data));

        return $data['contact'];
    }

    public function testSupplierDebtInThreeInstallmentsPaymentsAndAdvanceConfirmation(): void
    {
        $owner = $this->ownerToken();
        $contact = $this->supplier($owner);
        self::assertSame(['supplier', 'Ets Kamga Import', '+8613800138000', 'ventes@kamga.cm', true, 'none'], [$contact['kind'], $contact['name'], $contact['phone'], $contact['email'], $contact['remind'], $contact['status']]);
        $id = $contact['id'];

        // 2 000 000 FCFA en 3 échéances
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/debts", $owner, [
            'label'        => 'Conteneur chaussures',
            'amount'       => 2_000_000,
            'takenOn'      => $this->day(),
            'installments' => [
                ['dueOn' => $this->day(40), 'amount' => 700_000],
                ['dueOn' => $this->day(10), 'amount' => 700_000],
                ['dueOn' => $this->day(70), 'amount' => 600_000],
            ],
        ]);
        self::assertSame(201, $this->httpStatus(), json_encode($data));
        $c = $data['contact'];
        self::assertSame([2_000_000, 0, 2_000_000, 'open'], [$c['totalDue'], $c['paid'], $c['remaining'], $c['status']]);
        self::assertSame(['date' => $this->day(10), 'amount' => 700_000], $c['nextDue']);
        self::assertSame([$this->day(10), $this->day(40), $this->day(70)], array_column($c['debts'][0]['installments'], 'dueOn'), 'échéances triées par date');

        // Versement de 200 000 : la première échéance est entamée
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/payments", $owner, ['amount' => 200_000, 'paidOn' => $this->day(), 'method' => 'cash', 'note' => 'Remis à Paul']);
        self::assertSame(201, $this->httpStatus(), json_encode($data));
        $c = $data['contact'];
        self::assertSame([200_000, 1_800_000, 'partial'], [$c['paid'], $c['remaining'], $c['status']]);
        self::assertSame(['paid' => 200_000, 'remaining' => 500_000, 'status' => 'partial'], array_intersect_key($c['debts'][0]['installments'][0], ['paid' => 1, 'remaining' => 1, 'status' => 1]));
        self::assertSame(['date' => $this->day(10), 'amount' => 500_000], $c['nextDue']);
        self::assertSame('espèces', $c['payments'][0]['methodLabel']);

        // Plus que le reste : refusé sans confirmation (faute de frappe), accepté comme avance sinon
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/payments", $owner, ['amount' => 2_000_000, 'paidOn' => $this->day(), 'method' => 'bank']);
        self::assertSame(422, $this->httpStatus());
        self::assertSame(['PAYMENT_EXCEEDS_REMAINING', 1_800_000], [$data['code'], $data['details']['remaining']]);
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/payments", $owner, ['amount' => 2_000_000, 'paidOn' => $this->day(), 'method' => 'bank', 'allowAdvance' => true]);
        self::assertSame(201, $this->httpStatus(), json_encode($data));
        self::assertSame([0, 200_000, 'paid', null], [$data['contact']['remaining'], $data['contact']['advance'], $data['contact']['status'], $data['contact']['nextDue']]);

        // Annulation du gros versement, avec motif : le compte revient
        $paymentId = $data['contact']['payments'][0]['id'];
        $this->adminApi('POST', "/api/gestion/payments/$paymentId/cancel", $owner, ['reason' => 'x']);
        self::assertSame(422, $this->httpStatus());
        $data = $this->adminApi('POST', "/api/gestion/payments/$paymentId/cancel", $owner, ['reason' => 'Montant tapé deux fois']);
        self::assertSame(200, $this->httpStatus(), json_encode($data));
        self::assertSame([1_800_000, 0, 'partial'], [$data['contact']['remaining'], $data['contact']['advance'], $data['contact']['status']]);
        self::assertSame('Montant tapé deux fois', $data['contact']['payments'][0]['cancelled']['reason']);
        $this->adminApi('POST', "/api/gestion/payments/$paymentId/cancel", $owner, ['reason' => 'Encore']);
        self::assertSame(409, $this->httpStatus());

        // Historique : chaque action laisse une phrase
        $labels = $this->em()->getConnection()->fetchFirstColumn('SELECT label FROM gestion_events ORDER BY id');
        self::assertCount(5, $labels, implode(' | ', $labels));
        self::assertStringContainsString('Nouvelle fiche fournisseur : Ets Kamga Import', $labels[0]);
        self::assertStringContainsString('Conteneur chaussures', $labels[1]);
        self::assertStringContainsString("Versement de 200\u{202F}000\u{202F}FCFA à Ets Kamga Import (espèces)", $labels[2]);
        self::assertStringContainsString('Versement annulé', $labels[4]);
    }

    public function testOverdueAndDueTodayAcrossSuppliersAndPartners(): void
    {
        $owner = $this->ownerToken();
        $supplier = $this->supplier($owner);
        $this->adminApi('POST', "/api/gestion/contacts/{$supplier['id']}/debts", $owner, [
            'label' => 'Sacs', 'amount' => 300_000, 'takenOn' => $this->day(), 'installments' => [['dueOn' => $this->day(5), 'amount' => 100_000], ['dueOn' => $this->day(20), 'amount' => 200_000]],
        ]);
        $partner = $this->adminApi('POST', '/api/gestion/contacts', $owner, ['kind' => 'partner', 'name' => 'Boutique Mvog-Mbi'])['contact'];
        self::assertSame(201, $this->httpStatus());
        $this->adminApi('POST', "/api/gestion/contacts/{$partner['id']}/debts", $owner, [
            'label' => 'Robes enfants', 'amount' => 90_000, 'takenOn' => $this->day(), 'installments' => [['dueOn' => $this->day(8), 'amount' => 90_000]],
        ]);
        self::assertSame(201, $this->httpStatus());

        // 8 jours plus tard : l'échéance du fournisseur est en retard, celle du partenaire tombe aujourd'hui
        $this->clock->modify('+8 days');
        $supplierNow = $this->adminApi('GET', "/api/gestion/contacts/{$supplier['id']}", $owner)['contact'];
        self::assertSame(['overdue', 100_000, $this->day(-3)], [$supplierNow['status'], $supplierNow['overdue'], $supplierNow['overdueSince']]);
        self::assertSame('overdue', $supplierNow['debts'][0]['installments'][0]['status']);
        self::assertSame(['date' => $this->day(12), 'amount' => 200_000], $supplierNow['nextDue']);

        $dues = $this->adminApi('GET', '/api/gestion/dues?days=14', $owner);
        self::assertSame(200, $this->httpStatus(), json_encode($dues));
        self::assertSame([['Ets Kamga Import', 100_000]], array_map(static fn ($d) => [$d['contact']['name'], $d['remaining']], $dues['overdue']));
        self::assertSame([['Boutique Mvog-Mbi', 'partner', 90_000]], array_map(static fn ($d) => [$d['contact']['name'], $d['contact']['kind'], $d['remaining']], $dues['dueToday']));
        self::assertSame([200_000], array_column($dues['upcoming'], 'remaining'));

        // Listes par sens, avec leurs totaux
        $suppliers = $this->adminApi('GET', '/api/gestion/contacts?kind=supplier', $owner);
        self::assertSame(['count' => 1, 'remaining' => 300_000, 'overdue' => 100_000, 'dueToday' => 0, 'next7Days' => 0, 'advance' => 0], $suppliers['totals']);
        $partners = $this->adminApi('GET', '/api/gestion/contacts?kind=partner', $owner);
        self::assertSame([1, 90_000, 90_000], [$partners['totals']['count'], $partners['totals']['remaining'], $partners['totals']['dueToday']]);
        self::assertSame(['Boutique Mvog-Mbi'], array_column($partners['contacts'], 'name'));

        // Paiement reçu du partenaire : soldé
        $data = $this->adminApi('POST', "/api/gestion/contacts/{$partner['id']}/payments", $owner, ['amount' => 90_000, 'paidOn' => $this->day(), 'method' => 'orange']);
        self::assertSame([0, 'paid'], [$data['contact']['remaining'], $data['contact']['status']]);
        self::assertStringContainsString('reçu de Boutique Mvog-Mbi (Orange Money)', (string) $this->em()->getConnection()->fetchOne("SELECT label FROM gestion_events WHERE action = 'payment.created' ORDER BY id DESC"));

        // Archivée avec un reste : toujours comptée ; réactivée
        $data = $this->adminApi('PATCH', "/api/gestion/contacts/{$supplier['id']}", $owner, ['active' => false]);
        self::assertFalse($data['contact']['active']);
        self::assertSame(1, $this->adminApi('GET', '/api/gestion/contacts?kind=supplier', $owner)['totals']['count']);
        self::assertSame([], $this->adminApi('GET', '/api/gestion/dues', $owner)['overdue'], 'les fiches archivées ne sont pas rappelées');
    }

    public function testCancelledDebtNoLongerCountsAndPaymentsMoveToTheNextOne(): void
    {
        $owner = $this->ownerToken();
        $id = $this->supplier($owner)['id'];
        $first = $this->adminApi('POST', "/api/gestion/contacts/$id/debts", $owner, ['label' => 'Lot A', 'amount' => 100_000, 'takenOn' => $this->day(-10), 'installments' => [['dueOn' => $this->day(-5), 'amount' => 100_000]]]);
        $this->adminApi('POST', "/api/gestion/contacts/$id/debts", $owner, ['label' => 'Lot B', 'amount' => 50_000, 'takenOn' => $this->day(-2), 'installments' => [['dueOn' => $this->day(3), 'amount' => 50_000]]]);
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/payments", $owner, ['amount' => 120_000, 'paidOn' => $this->day(), 'method' => 'mtn']);
        // Lot A soldé (le plus ancien d'abord), Lot B entamé de 20 000
        $byLabel = array_column($data['contact']['debts'], null, 'label');
        self::assertSame(['paid', 100_000], [$byLabel['Lot A']['status'], $byLabel['Lot A']['paid']]);
        self::assertSame(['partial', 20_000, 30_000], [$byLabel['Lot B']['status'], $byLabel['Lot B']['paid'], $byLabel['Lot B']['remaining']]);

        // Lot A annulé : le versement couvre maintenant le Lot B, avec une avance
        $debtA = $byLabel['Lot A']['id'];
        $data = $this->adminApi('POST', "/api/gestion/debts/$debtA/cancel", $owner, ['reason' => 'Marchandise rendue']);
        self::assertSame(200, $this->httpStatus(), json_encode($data));
        $byLabel = array_column($data['contact']['debts'], null, 'label');
        self::assertSame('cancelled', $byLabel['Lot A']['status']);
        self::assertSame(['paid', 50_000], [$byLabel['Lot B']['status'], $byLabel['Lot B']['paid']]);
        self::assertSame([50_000, 0, 70_000, 'paid'], [$data['contact']['totalDue'], $data['contact']['remaining'], $data['contact']['advance'], $data['contact']['status']]);
        $this->adminApi('POST', "/api/gestion/debts/$debtA/cancel", $owner, ['reason' => 'Encore']);
        self::assertSame(409, $this->httpStatus());
        unset($first);
    }

    public function testValidation(): void
    {
        $owner = $this->ownerToken();
        $this->adminApi('POST', '/api/gestion/contacts', $owner, ['kind' => 'client', 'name' => 'X']);
        self::assertSame(422, $this->httpStatus());
        $data = $this->adminApi('POST', '/api/gestion/contacts', $owner, ['kind' => 'supplier', 'name' => 'Bon Fournisseur', 'phone' => '12', 'email' => 'pas-un-mail']);
        self::assertSame(422, $this->httpStatus());
        self::assertSame(['phone', 'email'], array_keys($data['details']));
        // Téléphone camerounais écrit +2376…
        $data = $this->adminApi('POST', '/api/gestion/contacts', $owner, ['kind' => 'partner', 'name' => 'Boutique Akwa', 'phone' => '6 77 11 22 33']);
        self::assertSame('+237677112233', $data['contact']['phone']);
        $id = $data['contact']['id'];

        $base = ['label' => 'Lot', 'amount' => 100_000, 'takenOn' => $this->day()];
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/debts", $owner, $base + ['installments' => [['dueOn' => $this->day(5), 'amount' => 60_000], ['dueOn' => $this->day(9), 'amount' => 30_000]]]);
        self::assertSame(422, $this->httpStatus());
        self::assertStringContainsString('doit faire le montant', $data['details']['installments']);
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/debts", $owner, $base + ['installments' => [['dueOn' => $this->day(-1), 'amount' => 100_000]]]);
        self::assertSame('Échéance 1 : pas avant le jour de la marchandise.', $data['details']['installments.0.dueOn']);
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/debts", $owner, ['takenOn' => $this->day(1)] + $base + ['installments' => [['dueOn' => $this->day(5), 'amount' => 100_000]]]);
        self::assertSame('Ce jour n’est pas encore arrivé.', $data['details']['takenOn']);
        $this->adminApi('POST', "/api/gestion/contacts/$id/debts", $owner, $base + ['installments' => []]);
        self::assertSame(422, $this->httpStatus());
        $data = $this->adminApi('POST', "/api/gestion/contacts/$id/payments", $owner, ['amount' => 0, 'paidOn' => $this->day(1), 'method' => 'cheque']);
        self::assertSame(['amount', 'paidOn', 'method'], array_keys($data['details']));
        $this->adminApi('GET', '/api/gestion/contacts/999999', $owner);
        self::assertSame(404, $this->httpStatus());
    }

    public function testOnlyManagersAndOwnersReachSuppliersAndPartners(): void
    {
        $owner = $this->ownerToken();
        $id = $this->supplier($owner)['id'];
        $cashier = $this->createAdmin(Admin::ROLE_CASHIER, 'caisse.g2@drchoco.cm', 'Yaoundé');
        $manager = $this->createAdmin(Admin::ROLE_MANAGER, 'gerant.g2@drchoco.cm');
        foreach ([$this->tokenFor($cashier), $this->sellerToken('Yaoundé')] as $token) {
            foreach (['/api/gestion/contacts', "/api/gestion/contacts/$id", '/api/gestion/dues'] as $uri) {
                $this->adminApi('GET', $uri, $token);
                self::assertSame(403, $this->httpStatus(), $uri);
            }
            $this->adminApi('POST', "/api/gestion/contacts/$id/payments", $token, ['amount' => 1000, 'paidOn' => $this->day(), 'method' => 'cash']);
            self::assertSame(403, $this->httpStatus());
        }
        $this->adminApi('GET', '/api/gestion/contacts?kind=supplier', $this->tokenFor($manager));
        self::assertSame(200, $this->httpStatus());
    }
}
