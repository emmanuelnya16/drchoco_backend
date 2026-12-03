<?php

namespace App\Tests\Api\Reservation;

use App\Tests\AdminReservationTestCase;
use App\Tests\Fake\RecordingPushTransport;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Acomptes (02/12/2026) : le client choisit au premier paiement 20, 50, 75 ou 100 % du total, à payer dans le délai
 * habituel (24 h) ; une fois l'acompte validé, le reste se paie en une fois, au plus tard 7 jours après la réservation,
 * avant toute préparation. Reste non payé à temps ou annulation par le client : l'acompte est rendu en MALOWS (jamais
 * remboursé). Annulation par la boutique : l'acompte est remboursé.
 *
 * Réservation de départ : hoodie-barbele-noir, retrait à Yaoundé, 45 000 FCFA.
 */
final class DepositTest extends AdminReservationTestCase
{
    private const NNBSP = "\u{202F}";
    private const CLIENT_DEVICE = 'https://fcm.googleapis.com/fcm/send/telephone-client-acompte';

    /** @return array{token: string, ref: string} réservation créée, rien payé */
    private function reservation(): array
    {
        $token = $this->loginNamed();
        $data = $this->reserve($token, $this->pickup());
        self::assertSame(201, $this->httpStatus(), json_encode($data));

        return ['token' => $token, 'ref' => $data['ref']];
    }

    /** @return array<string, mixed> réponse de l'envoi de la preuve */
    private function proof(string $token, string $ref, string $label, ?string $percent = null): array
    {
        $fields = ['operator' => 'orange'] + ($percent !== null ? ['percent' => $percent] : []);

        return $this->uploadProof($token, $ref, $this->file(self::pngWithText('Comment', $label . ' ' . $ref)), $fields);
    }

    /** Acompte envoyé puis validé par le propriétaire. @return array{token: string, ref: string, owner: string} */
    private function depositPaid(string $percent = '20'): array
    {
        ['token' => $token, 'ref' => $ref] = $this->reservation();
        $this->proof($token, $ref, 'acompte', $percent);
        self::assertSame(201, $this->httpStatus());
        $owner = $this->ownerToken();
        $data = $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $owner, []);
        self::assertSame([200, 'deposit_paid'], [$this->httpStatus(), $data['reservation']['status'] ?? null], json_encode($data));

        return ['token' => $token, 'ref' => $ref, 'owner' => $owner];
    }

    private function command(string $name): string
    {
        $tester = new CommandTester((new Application(static::$kernel))->find($name));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    private function coins(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT coins FROM users WHERE phone = ?', [self::PHONE]);
    }

    private static function fcfa(string $digits): string
    {
        return str_replace(' ', self::NNBSP, $digits) . self::NNBSP . 'FCFA';
    }

    public function testTheClientPaysADepositThenTheBalanceInOneGo(): void
    {
        ['token' => $token, 'ref' => $ref] = $this->reservation();
        $created = $this->clientDetail($token, $ref);
        self::assertSame(45000, $created['total']);
        self::assertSame('first', $created['payment']['stage']);
        self::assertNull($created['payment']['percent']);
        self::assertSame([0, 45000], [$created['payment']['amountPaid'], $created['payment']['balanceDue']]);
        // Parts proposées, arrondies à la centaine supérieure par le serveur (75 % de 45 000 = 33 750 → 33 800)
        self::assertSame([
            ['percent' => 20, 'amount' => 9000], ['percent' => 50, 'amount' => 22500],
            ['percent' => 75, 'amount' => 33800], ['percent' => 100, 'amount' => 45000],
        ], $created['payment']['choices']);
        $createdAt = new \DateTimeImmutable($created['createdAt']);
        self::assertSame($createdAt->modify('+7 days')->getTimestamp(), (new \DateTimeImmutable($created['payment']['balanceDueAt']))->getTimestamp());
        self::assertSame($createdAt->modify('+24 hours')->getTimestamp(), (new \DateTimeImmutable($created['expiresAt']))->getTimestamp(), 'acompte : délai habituel de 24 h');

        // Acompte de 20 %
        $data = $this->proof($token, $ref, 'acompte', '20');
        self::assertSame(201, $this->httpStatus(), json_encode($data));
        self::assertSame(['pending_validation', 'deposit', 9000], [$data['status'], $data['proof']['kind'], $data['proof']['amount']]);
        self::assertSame($data['proof'], $data['reservation']['proof']);
        self::assertSame('Capture Orange Money reçue : acompte de ' . self::fcfa('9 000') . ' (20 %).', end($data['reservation']['timeline'])['note']);
        self::assertSame(20, $data['reservation']['payment']['percent']);

        // Validation de l'acompte : pas de paiement complet, pas de préparation
        $owner = $this->ownerToken();
        $seen = ['expectedStatus' => 'pending_validation', 'proofSha256' => $data['proof']['sha256']];
        $validated = $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $owner, $seen)['reservation'];
        self::assertSame(['deposit_paid', 'accepted'], [$validated['status'], $validated['proof']['status']]);
        self::assertArrayNotHasKey('paidAt', $validated);
        self::assertSame(['balance', 9000, 36000], [$validated['payment']['stage'], $validated['payment']['amountPaid'], $validated['payment']['balanceDue']]);
        self::assertSame($validated['payment']['balanceDueAt'], $validated['expiresAt'], 'échéance = date limite du reste');
        self::assertSame('Acompte de ' . self::fcfa('9 000') . ' validé par la boutique. Reste à payer : ' . self::fcfa('36 000') . '.', end($validated['timeline'])['note']);
        $timeline = \count($validated['timeline']);

        // Second clic sur la même preuve : rien, jamais la validation du reste
        $again = $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $owner, $seen);
        self::assertSame(200, $this->httpStatus(), json_encode($again));
        self::assertSame('deposit_paid', $again['reservation']['status']);
        self::assertCount($timeline, $again['reservation']['timeline']);
        $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $owner, []);
        self::assertSame('deposit_paid', $this->adminDetail($owner, $ref)['reservation']['status'], 'sans rien voir : rien de plus');

        // Pas de préparation avant le paiement complet
        $this->adminApi('POST', "/api/admin/reservations/$ref/status", $owner, ['status' => 'preparing']);
        self::assertSame(422, $this->httpStatus());
        $this->packageReady($owner, $ref, [$this->photo()]);
        self::assertSame(422, $this->httpStatus());

        // Les 24 h du premier paiement passent : rien n'expire
        $this->wait(30 * 3600);
        self::assertStringContainsString('0 réservation(s) expirée(s)', $this->command('app:reservations:expire'));
        $detail = $this->clientDetail($token, $ref);
        self::assertSame(['deposit_paid', true], [$detail['status'], $detail['cancellable']]);
        self::assertArrayNotHasKey('choices', $detail['payment'], 'parts proposées seulement au premier paiement');
        $pending = $this->getJson('/api/reservations?status=reserved', $token);
        self::assertSame([$ref], array_column($pending, 'ref'), 'le reste à payer est dans la liste « à payer »');
        $summary = $this->getJson('/api/reservations/summary', $token);
        self::assertSame(1, $summary['needsAction']);

        // Preuve du reste : montant = reste, la part envoyée est ignorée
        $balance = $this->proof($token, $ref, 'reste', '50');
        self::assertSame(201, $this->httpStatus(), json_encode($balance));
        self::assertSame(['pending_validation', 'balance', 36000], [$balance['status'], $balance['proof']['kind'], $balance['proof']['amount']]);
        self::assertSame('Capture Orange Money reçue : reste de ' . self::fcfa('36 000') . '.', end($balance['reservation']['timeline'])['note']);
        self::assertFalse($balance['reservation']['cancellable'], 'reste en vérification : pas d’annulation');
        $refused = $this->api('POST', "/api/reservations/$ref/cancel", $token, ['acceptDepositLoss' => true]);
        self::assertSame([422, 'CANCEL_NOT_ALLOWED'], [$this->httpStatus(), $refused['code']]);
        self::assertStringContainsString('reste est en cours de vérification', $refused['message']);

        // Validation du reste : confirmée, tout payé
        $done = $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $owner, ['expectedStatus' => 'pending_validation', 'proofSha256' => $balance['proof']['sha256']])['reservation'];
        self::assertSame(['confirmed', 'paid', 45000, 0], [$done['status'], $done['payment']['stage'], $done['payment']['amountPaid'], $done['payment']['balanceDue']]);
        self::assertArrayHasKey('paidAt', $done);
        self::assertSame('Reste du paiement validé par la boutique.', end($done['timeline'])['note']);
        $audit = $this->auditRecords('payment.validated');
        self::assertSame([['deposit', 9000], ['balance', 36000]], array_map(fn (array $r) => [$r['data']['kind'] ?? null, $r['data']['amount'] ?? null], $audit), json_encode($audit));
        $this->adminApi('POST', "/api/admin/reservations/$ref/status", $owner, ['status' => 'preparing']);
        self::assertSame(200, $this->httpStatus());
    }

    public function testTheDepositCaptureCannotProveTheBalance(): void
    {
        ['token' => $token, 'ref' => $ref] = $this->reservation();
        $this->proof($token, $ref, 'acompte', '50');
        $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $this->ownerToken(), []);

        $data = $this->proof($token, $ref, 'acompte');
        self::assertSame([409, 'DUPLICATE_PROOF'], [$this->httpStatus(), $data['code']]);
        self::assertStringContainsString('celle de votre acompte', $data['message']);
    }

    public function testOnlyTheOfferedSharesAreAccepted(): void
    {
        ['token' => $token, 'ref' => $ref] = $this->reservation();
        foreach (['10', '30', 'abc', '20.5', '-20'] as $percent) {
            $data = $this->proof($token, $ref, 'part ' . $percent, $percent);
            self::assertSame([400, 'VALIDATION_ERROR'], [$this->httpStatus(), $data['code']], $percent);
            self::assertArrayHasKey('percent', $data['details']);
        }
        // Absente (ancienne version de l'app) : tout le total
        $data = $this->proof($token, $ref, 'tout');
        self::assertSame([201, 'full', 45000], [$this->httpStatus(), $data['proof']['kind'], $data['proof']['amount']]);
        self::assertSame('Capture Orange Money reçue.', end($data['reservation']['timeline'])['note']);
        self::assertSame(100, $data['reservation']['payment']['percent']);
    }

    public function testAnUnpaidBalanceBecomesMalowsAndTheItemsGoBackOnSale(): void
    {
        ['token' => $token, 'ref' => $ref] = $this->depositPaid('50');
        $before = $this->coins();
        $stock = $this->stock(self::YDE_VARIANT);

        $this->wait(7 * 24 * 3600 + 60);
        self::assertStringContainsString('1 réservation(s) expirée(s)', $this->command('app:reservations:expire'));
        $detail = $this->clientDetail($token, $ref);
        self::assertSame(['expired', 11250], [$detail['status'], $detail['payment']['depositCredit']]);
        self::assertSame(['first', 22500, 0], [$detail['payment']['stage'], $detail['payment']['amountPaid'], $detail['payment']['balanceDue']], 'terminée : plus rien n’est dû');
        self::assertSame('Reste non payé à temps : acompte de ' . self::fcfa('22 500') . ' rendu en 11' . self::NNBSP . '250 MALOWS, articles remis en vente.', end($detail['timeline'])['note']);
        self::assertSame($before + 11250, $this->coins());
        self::assertSame($stock + 1, $this->stock(self::YDE_VARIANT));
        $movement = $this->em()->getConnection()->fetchAssociative("SELECT amount, reason, reward_key FROM coin_movements WHERE reason = 'deposit'");
        self::assertSame(['11250', 'deposit'], [(string) $movement['amount'], $movement['reason']]);
        self::assertFalse($this->adminDetail($this->ownerToken(), $ref)['reservation']['refundDue'], 'converti : rien à rembourser');

        // Jamais deux fois
        $this->command('app:reservations:expire');
        self::assertSame($before + 11250, $this->coins());
        $data = $this->proof($token, $ref, 'trop tard');
        self::assertSame([410, 'RESERVATION_EXPIRED'], [$this->httpStatus(), $data['code']]);
    }

    public function testAProofSentAfterTheBalanceDeadlineConvertsTheDeposit(): void
    {
        ['token' => $token, 'ref' => $ref] = $this->depositPaid();
        $this->wait(7 * 24 * 3600 + 60);

        $data = $this->proof($token, $ref, 'reste en retard');
        self::assertSame([410, 'RESERVATION_EXPIRED'], [$this->httpStatus(), $data['code']]);
        self::assertStringContainsString('rendu en 4' . self::NNBSP . '500 MALOWS', $data['message']);
        self::assertSame(4500, (int) $this->em()->getConnection()->fetchOne('SELECT deposit_credit FROM reservations WHERE ref = ?', [$ref]));
    }

    public function testTheClientMustAcceptLosingTheDepositToCancel(): void
    {
        ['token' => $token, 'ref' => $ref, 'owner' => $owner] = $this->depositPaid();
        $before = $this->coins();

        $data = $this->api('POST', "/api/reservations/$ref/cancel", $token, []);
        self::assertSame([409, 'DEPOSIT_WOULD_BE_LOST'], [$this->httpStatus(), $data['code']]);
        self::assertSame(['amountPaid' => 9000, 'coins' => 4500, 'refund' => 0], $data['details']);
        self::assertSame('deposit_paid', $this->clientDetail($token, $ref)['status']);

        $data = $this->api('POST', "/api/reservations/$ref/cancel", $token, ['acceptDepositLoss' => true]);
        self::assertSame(200, $this->httpStatus(), json_encode($data));
        self::assertSame(['status', 'reservation'], array_keys($data));
        self::assertSame(['cancelled', 4500], [$data['status'], $data['reservation']['payment']['depositCredit']]);
        self::assertSame('Annulée par le client. Acompte de ' . self::fcfa('9 000') . ' rendu en 4' . self::NNBSP . '500 MALOWS.', end($data['reservation']['timeline'])['note']);
        self::assertSame($before + 4500, $this->coins());
        $admin = $this->adminDetail($owner, $ref)['reservation'];
        self::assertFalse($admin['refundDue']);
        $done = $this->getJson('/api/reservations?scope=done', $token);
        self::assertSame([$ref, 4500], [$done['items'][0]['ref'], $done['items'][0]['depositCredit'] ?? null], 'historique : MALOWS donnés');
    }

    public function testPayingTheBalanceThenCancellingStillKeepsTheDeposit(): void
    {
        ['token' => $token, 'ref' => $ref, 'owner' => $owner] = $this->depositPaid();
        $balance = $this->proof($token, $ref, 'reste');
        $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $owner, ['expectedStatus' => 'pending_validation', 'proofSha256' => $balance['proof']['sha256']]);
        $confirmed = $this->clientDetail($token, $ref);
        self::assertSame(['confirmed', 9000], [$confirmed['status'], $confirmed['payment']['depositAmount']]);
        $before = $this->coins();

        $data = $this->api('POST', "/api/reservations/$ref/cancel", $token, []);
        self::assertSame([409, 'DEPOSIT_WOULD_BE_LOST'], [$this->httpStatus(), $data['code']]);
        self::assertSame(['amountPaid' => 9000, 'coins' => 4500, 'refund' => 36000], $data['details']);
        self::assertStringContainsString('Le reste payé (' . self::fcfa('36 000') . ') vous sera remboursé', $data['message']);

        $data = $this->api('POST', "/api/reservations/$ref/cancel", $token, ['acceptDepositLoss' => true]);
        self::assertSame(['cancelled', 4500], [$data['status'], $data['reservation']['payment']['depositCredit']]);
        self::assertSame($before + 4500, $this->coins());
        $admin = $this->adminDetail($owner, $ref)['reservation'];
        self::assertSame([true, 36000], [$admin['refundDue'], $admin['refundAmount']], 'seul le reste est remboursé');
    }

    public function testTheShopCancelsAtTheClientsRequest(): void
    {
        ['ref' => $ref, 'owner' => $owner] = $this->depositPaid();
        $before = $this->coins();

        $data = $this->adminApi('POST', "/api/admin/reservations/$ref/cancel", $owner, ['reason' => 'Le client a appelé pour annuler', 'clientRequest' => true]);
        self::assertSame(200, $this->httpStatus(), json_encode($data));
        $admin = $this->adminDetail($owner, $ref)['reservation'];
        self::assertSame(['cancelled', false, 4500], [$admin['status'], $admin['refundDue'], $admin['payment']['depositCredit']]);
        self::assertSame('Le client a appelé pour annuler. Annulée à la demande du client : acompte de ' . self::fcfa('9 000') . ' rendu en 4' . self::NNBSP . '500 MALOWS.', end($admin['timeline'])['note']);
        self::assertSame($before + 4500, $this->coins());
    }

    public function testACancellationDuringTheBalanceCheckShowsTheCaptureToCheck(): void
    {
        ['token' => $token, 'ref' => $ref, 'owner' => $owner] = $this->depositPaid();
        $this->proof($token, $ref, 'reste');

        $this->adminApi('POST', "/api/admin/reservations/$ref/cancel", $owner, ['reason' => 'Rupture en boutique']);
        $admin = $this->adminDetail($owner, $ref)['reservation'];
        self::assertSame([true, 9000, 36000], [$admin['refundDue'], $admin['refundAmount'], $admin['refundToCheck']]);
        $row = $this->adminApi('GET', '/api/admin/reservations?tab=done', $owner)['items'][0];
        self::assertSame([$ref, 9000, 36000], [$row['ref'], $row['refundAmount'], $row['refundToCheck']]);
    }

    public function testCancellingJustAfterTheDeadlineSaysTheDepositWasKept(): void
    {
        ['token' => $token, 'ref' => $ref] = $this->depositPaid();
        $this->wait(7 * 24 * 3600 + 60);

        $data = $this->api('POST', "/api/reservations/$ref/cancel", $token, ['acceptDepositLoss' => true]);
        self::assertSame([422, 'CANCEL_NOT_ALLOWED', 'expired'], [$this->httpStatus(), $data['code'], $data['details']['status']]);
        self::assertSame('Le reste n’a pas été payé à temps : votre acompte a été rendu en 4' . self::NNBSP . '500 MALOWS et les articles ont été remis en vente.', $data['message']);
    }

    public function testAFullPaymentValidatedByHandAfterARejectedDepositIsAFullPayment(): void
    {
        ['token' => $token, 'ref' => $ref] = $this->reservation();
        $proof = $this->proof($token, $ref, 'acompte', '20');
        $owner = $this->ownerToken();
        $this->adminApi('POST', "/api/admin/reservations/$ref/reject-payment", $owner, ['reason' => 'Capture illisible', 'expectedStatus' => 'pending_validation', 'proofSha256' => $proof['proof']['sha256']]);

        $data = $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $owner, ['expectedStatus' => 'payment_rejected']);
        self::assertSame(['confirmed', 100, 45000, null], [$data['reservation']['status'], $data['reservation']['payment']['percent'], $data['reservation']['payment']['amountPaid'], $data['reservation']['payment']['depositAmount']]);
    }

    public function testTheShopRefundsTheDepositWhenItCancels(): void
    {
        ['ref' => $ref, 'owner' => $owner] = $this->depositPaid();
        $before = $this->coins();

        $this->adminApi('POST', "/api/admin/reservations/$ref/cancel", $owner, ['reason' => 'Article abîmé']);
        self::assertSame(200, $this->httpStatus());
        $admin = $this->adminDetail($owner, $ref)['reservation'];
        self::assertSame(['cancelled', true, 9000], [$admin['status'], $admin['refundDue'], $admin['refundAmount']]);
        $row = $this->adminApi('GET', '/api/admin/reservations?tab=done', $owner)['items'][0];
        self::assertSame([$ref, 9000], [$row['ref'], $row['refundAmount'] ?? null], 'liste : montant à rembourser');
        self::assertNull($admin['payment']['depositCredit']);
        self::assertSame($before, $this->coins(), 'remboursé, jamais converti');

        // Le client ne peut pas être effacé tant que le remboursement de l'acompte n'est pas clos
        $this->em()->clear();
        $tester = new CommandTester((new Application(static::$kernel))->find('app:customer'));
        $tester->setInputs(['oui']);
        $tester->execute(['telephone' => '690000001', '--erase' => true]);
        self::assertStringContainsString($ref, $tester->getDisplay());
        self::assertNotNull($this->userByPhone(), 'pas effacé');
    }

    public function testARejectedBalanceKeepsTheDepositAndTheDeadline(): void
    {
        ['token' => $token, 'ref' => $ref, 'owner' => $owner] = $this->depositPaid();
        $deadline = $this->clientDetail($token, $ref)['expiresAt'];
        $balance = $this->proof($token, $ref, 'reste flou');

        $seen = ['expectedStatus' => 'pending_validation', 'proofSha256' => $balance['proof']['sha256']];
        $data = $this->adminApi('POST', "/api/admin/reservations/$ref/reject-payment", $owner, ['reason' => 'Capture illisible'] + $seen);
        self::assertSame(200, $this->httpStatus(), json_encode($data));
        self::assertSame(['deposit_paid', 'rejected', $deadline], [$data['reservation']['status'], $data['reservation']['proof']['status'], $data['reservation']['expiresAt']]);
        $timeline = \count($data['reservation']['timeline']);
        $this->adminApi('POST', "/api/admin/reservations/$ref/reject-payment", $owner, ['reason' => 'Capture illisible'] + $seen);
        self::assertSame(200, $this->httpStatus(), 'double clic');
        self::assertCount($timeline, $this->adminDetail($owner, $ref)['reservation']['timeline']);

        $detail = $this->clientDetail($token, $ref);
        self::assertSame(['Capture illisible', 9000, 'balance'], [$detail['rejection']['reason'], $detail['payment']['amountPaid'], $detail['payment']['stage']]);

        $again = $this->proof($token, $ref, 'reste net');
        self::assertSame(201, $this->httpStatus());
        self::assertSame('Nouvelle preuve envoyée : reste de ' . self::fcfa('36 000') . '.', end($again['reservation']['timeline'])['note']);
        self::assertArrayNotHasKey('rejection', $again['reservation']);
    }

    public function testTheShopCanRecordTheBalanceWithoutACapture(): void
    {
        ['ref' => $ref, 'owner' => $owner] = $this->depositPaid('75');

        $data = $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $owner, ['expectedStatus' => 'deposit_paid', 'note' => 'Reste payé en boutique par Mobile Money.']);
        self::assertSame(200, $this->httpStatus(), json_encode($data));
        self::assertSame(['confirmed', 45000], [$data['reservation']['status'], $data['reservation']['payment']['amountPaid']]);
    }

    public function testADepositValidatedLateLeavesAtLeastADay(): void
    {
        ['token' => $token, 'ref' => $ref] = $this->reservation();
        $this->proof($token, $ref, 'acompte', '20');
        $this->wait(7 * 24 * 3600 - 3600); // preuve restée en vérification : n'expire jamais

        $data = $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $this->ownerToken(), []);
        self::assertSame('deposit_paid', $data['reservation']['status']);
        self::assertSame($this->clock->now()->getTimestamp() + 24 * 3600, (new \DateTimeImmutable($data['reservation']['expiresAt']))->getTimestamp());
    }

    public function testTheClientIsRemindedOfTheBalance(): void
    {
        /** @var RecordingPushTransport $transport */
        $transport = static::getContainer()->get('test.push_transport');
        ['token' => $token, 'ref' => $ref] = $this->depositPaid();
        $this->client->request('POST', '/api/push/subscribe', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(\App\Tests\Api\Push\PushSubscriptionTest::subscription(self::CLIENT_DEVICE)));
        self::assertSame(201, $this->httpStatus());
        $transport->reset();

        $this->wait(5 * 24 * 3600 + 3600); // à moins de 2 jours de la date limite
        self::assertStringContainsString('1 rappel(s)', $this->command('app:reservations:remind'));
        self::assertStringContainsString('0 rappel(s)', $this->command('app:reservations:remind'), 'une seule fois');
        $this->wait(2 * 24 * 3600 - 2 * 3600 - 600); // dernières 2 h
        self::assertStringContainsString('1 rappel(s)', $this->command('app:reservations:remind'));

        $sent = array_column($transport->sentTo(self::CLIENT_DEVICE), 'payload');
        self::assertSame(['expiring_soon', 'expiring_soon'], array_column($sent, 'type'));
        self::assertSame('Reste à payer', $sent[0]['title']);
        self::assertStringStartsWith("$ref : payez le reste (" . self::fcfa('36 000') . ') avant le ', $sent[0]['body']);
        self::assertStringContainsString('sinon votre acompte sera rendu en MALOWS', $sent[0]['body']);
        self::assertSame('Reste à payer bientôt', $sent[1]['title']);
    }

    public function testTheDepositPushesTellTheAmounts(): void
    {
        /** @var RecordingPushTransport $transport */
        $transport = static::getContainer()->get('test.push_transport');
        ['token' => $token, 'ref' => $ref] = $this->reservation();
        $this->client->request('POST', '/api/push/subscribe', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(\App\Tests\Api\Push\PushSubscriptionTest::subscription(self::CLIENT_DEVICE)));
        $this->proof($token, $ref, 'acompte', '20');
        $transport->reset();

        $this->adminApi('POST', "/api/admin/reservations/$ref/validate-payment", $this->ownerToken(), []);
        $sent = array_column($transport->sentTo(self::CLIENT_DEVICE), 'payload');
        self::assertSame(['payment_validated', 'Acompte validé ✓'], [$sent[0]['type'], $sent[0]['title']]);
        self::assertStringStartsWith("$ref : acompte de " . self::fcfa('9 000') . ' reçu. Payez le reste (' . self::fcfa('36 000') . ') avant ', $sent[0]['body']);
    }

    public function testTheOwnerSetsTheShares(): void
    {
        $owner = $this->ownerToken();
        $data = $this->adminApi('PATCH', '/api/admin/settings', $owner, ['deposit' => ['choices' => [100, 30], 'balanceDays' => 5]]);
        self::assertSame(200, $this->httpStatus(), json_encode($data));
        self::assertSame(['minPercent' => 30, 'choices' => [30, 100], 'balanceDays' => 5], $this->getJson('/api/settings/public')['deposit']);

        // Un autre réglage enregistré ne perd pas les acomptes
        $this->adminApi('PATCH', '/api/admin/settings', $owner, ['reservationHoldHours' => 12]);
        self::assertSame([30, 100], $this->getJson('/api/settings/public')['deposit']['choices']);

        foreach ([['choices' => [10, 100]], ['choices' => [20, 50]], ['choices' => [20, 20, 100]], ['balanceDays' => 0], ['balanceDays' => 31]] as $bad) {
            $error = $this->adminApi('PATCH', '/api/admin/settings', $owner, ['deposit' => $bad]);
            self::assertSame('VALIDATION_ERROR', $error['code'] ?? null, json_encode($bad));
        }
        // Le reste ne peut pas être dû avant la fin du délai de l'acompte
        $error = $this->adminApi('PATCH', '/api/admin/settings', $owner, ['reservationHoldHours' => 48, 'deposit' => ['balanceDays' => 2]]);
        self::assertSame('VALIDATION_ERROR', $error['code'] ?? null);
        self::assertArrayHasKey('deposit.balanceDays', $error['details']);

        // Les nouvelles réservations suivent le réglage
        ['token' => $token, 'ref' => $ref] = $this->reservation();
        $detail = $this->clientDetail($token, $ref);
        self::assertSame([30, 100], array_column($detail['payment']['choices'], 'percent'));
        self::assertSame((new \DateTimeImmutable($detail['createdAt']))->modify('+5 days')->getTimestamp(), (new \DateTimeImmutable($detail['payment']['balanceDueAt']))->getTimestamp());
    }
}
