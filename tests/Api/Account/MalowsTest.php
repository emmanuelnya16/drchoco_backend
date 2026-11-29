<?php

namespace App\Tests\Api\Account;

use App\Repository\UserRepository;
use App\Tests\AdminReservationTestCase;

/**
 * MALOWS (29/11/2026, App\Wallet\MalowRules) : 1 MALOW = 2 FCFA, 1 000 offerts à l'inscription, 2 % du prix des articles
 * payé rendus quand l'achat est retiré ou livré, parrainage (50 à l'inscription du filleul, 250 à son premier achat
 * terminé), 50 pour un partage du lien au plus une fois tous les 7 jours ; montants réglables par le super admin.
 * hoodie-barbele-noir : 45 000 FCFA (Yaoundé, retrait sans frais).
 */
final class MalowsTest extends AdminReservationTestCase
{
    private const FRIEND = '+237690000002';
    private const OTHER = '+237690000003';

    /** @return array<string, mixed> */
    private function wallet(string $token): array
    {
        $data = $this->api('GET', '/api/me/wallet', $token);
        self::assertSame(200, $this->httpStatus(), json_encode($data));

        return $data;
    }

    /** Connexion avec le code d'un lien de parrainage. @return array<string, mixed> réponse de /auth/otp/verify */
    private function loginWithReferral(string $phone, string $referralCode): array
    {
        $this->requestCode($phone);
        self::assertSame(200, $this->httpStatus());
        $data = $this->postJson('/api/auth/otp/verify', ['phone' => $phone, 'code' => $this->sms()->lastCodeFor($phone), 'referralCode' => $referralCode]);
        self::assertSame(200, $this->httpStatus(), json_encode($data));

        return $data;
    }

    /** Réservation du client payée, préparée puis retirée à la boutique. */
    private function completedPickup(string $phone, array $body = []): string
    {
        ['ref' => $ref] = $this->reservationWithProof($body, $phone);
        $owner = $this->ownerToken();
        $this->adminApi('POST', '/api/admin/reservations/' . $ref . '/validate-payment', $owner, []);
        self::assertSame(200, $this->httpStatus());
        $this->packageReady($owner, $ref, [$this->photo('colis ' . $ref)]);
        self::assertSame(200, $this->httpStatus());
        $data = $this->adminApi('POST', '/api/admin/reservations/' . $ref . '/status', $owner, ['status' => 'picked_up']);
        self::assertSame(200, $this->httpStatus(), json_encode($data));

        return $ref;
    }

    /** @return list<array{reason: string, amount: int}> mouvements du plus récent au plus ancien */
    private static function moves(array $wallet): array
    {
        return array_map(fn (array $m) => ['reason' => $m['reason'], 'amount' => $m['amount']], $wallet['movements']);
    }

    public function testANewClientGetsAThousandMalowsAndSeesItsWallet(): void
    {
        $login = $this->login();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame([1000, 1000], [$response['welcomeCoins'], $login['user']['coins']]);

        self::assertSame(
            ['valueFcfa' => 2, 'welcomeBonus' => 1000, 'purchasePercent' => 2, 'referralSignupBonus' => 50, 'referralPurchaseBonus' => 250, 'shareBonus' => 50, 'shareEveryDays' => 7],
            $this->getJson('/api/settings/public')['coins'] ?? null,
        );

        $wallet = $this->wallet($login['token']);
        self::assertSame([1000, 2000, 1000, 0], [$wallet['balance'], $wallet['valueFcfa'], $wallet['earned'], $wallet['spent']]);
        self::assertMatchesRegularExpression('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{6}$/', $wallet['referralCode']);
        self::assertSame(['signedUp' => 0, 'purchased' => 0], $wallet['referrals']);
        self::assertSame(['bonus' => 50, 'everyDays' => 7, 'availableAt' => null], $wallet['share']);
        self::assertSame([['reason' => 'welcome', 'amount' => 1000]], self::moves($wallet));
        self::assertSame(1000, $wallet['movements'][0]['balanceAfter']);
        // Le code ne change plus
        self::assertSame($wallet['referralCode'], $this->wallet($login['token'])['referralCode']);

        // Sans connexion : refusé
        $this->api('GET', '/api/me/wallet', null);
        self::assertSame(401, $this->httpStatus());
    }

    public function testTheReferrerEarnsAtSignupThenAtTheFirstFinishedPurchaseOnly(): void
    {
        $referrer = $this->loginNamed();
        $code = $this->wallet($referrer)['referralCode'];

        // Le filleul arrive par le lien (casse et espaces ignorés)
        $friend = $this->loginWithReferral(self::FRIEND, ' ' . strtolower($code) . ' ');
        self::assertSame([true, 1000], [$friend['isNewUser'], $friend['welcomeCoins']]);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertSame(self::PHONE, $users->findByPhone(self::FRIEND)?->getReferredBy()?->getPhone());

        $wallet = $this->wallet($referrer);
        self::assertSame(1050, $wallet['balance']);
        self::assertSame(['signedUp' => 1, 'purchased' => 0], $wallet['referrals']);
        self::assertSame(['reason' => 'referral_signup', 'amount' => 50], self::moves($wallet)[0]);
        self::assertArrayNotHasKey('refereeName', $wallet['movements'][0], 'prénom pas encore donné');

        // Premier achat du filleul retiré : 2 % de 45 000 FCFA = 900 FCFA = 450 MALOWS pour lui, 250 pour le parrain
        $this->completedPickup(self::FRIEND);
        $wallet = $this->wallet($referrer);
        self::assertSame(1300, $wallet['balance']);
        self::assertSame(['signedUp' => 1, 'purchased' => 1], $wallet['referrals']);
        self::assertSame(['reason' => 'referral_buy', 'amount' => 250], self::moves($wallet)[0]);
        self::assertSame('Junior', $wallet['movements'][0]['refereeName'], 'prénom du filleul, jamais son numéro');
        self::assertArrayHasKey('reservationRef', $wallet['movements'][0]);
        self::assertSame(1450, $users->findByPhone(self::FRIEND)?->getCoins());

        // Deuxième achat du filleul : rien de plus pour le parrain
        $this->completedPickup(self::FRIEND);
        self::assertSame(1300, $this->wallet($referrer)['balance']);
        $this->em()->clear();
        self::assertSame(1900, $users->findByPhone(self::FRIEND)?->getCoins());

        // Un compte qui existe déjà ne devient pas filleul ; un code inconnu est ignoré
        $again = $this->loginWithReferral(self::PHONE, $code);
        self::assertFalse($again['isNewUser']);
        $other = $this->loginWithReferral(self::OTHER, 'ZZZZZ9');
        self::assertSame([true, 1000], [$other['isNewUser'], $other['welcomeCoins']]);
        $this->em()->clear();
        self::assertNull($users->findByPhone(self::OTHER)?->getReferredBy());
        self::assertNull($users->findByPhone(self::PHONE)?->getReferredBy());
        self::assertSame(1300, $this->wallet($referrer)['balance']);
    }

    public function testThePurchaseRewardCountsOnlyWhatWasPaidForTheArticles(): void
    {
        $token = $this->loginNamed();
        // 1 000 MALOWS utilisés = 2 000 FCFA de réduction : 43 000 FCFA payés, 2 % = 860 FCFA = 430 MALOWS
        $ref = $this->completedPickup(self::PHONE, $this->pickup() + ['useCoins' => true, 'expectedTotal' => 43000]);

        $wallet = $this->wallet($token);
        self::assertSame(430, $wallet['balance']);
        self::assertSame([1430, 1000], [$wallet['earned'], $wallet['spent']]);
        self::assertSame([['reason' => 'purchase', 'amount' => 430], ['reason' => 'spent', 'amount' => -1000], ['reason' => 'welcome', 'amount' => 1000]], self::moves($wallet));
        self::assertSame($ref, $wallet['movements'][0]['reservationRef']);

        // Validé, prêt : rien tant que le colis n'est pas retiré
        ['ref' => $pending] = $this->reservationWithProof();
        $owner = $this->ownerToken();
        $this->adminApi('POST', '/api/admin/reservations/' . $pending . '/validate-payment', $owner, []);
        $this->packageReady($owner, $pending, [$this->photo('colis 2')]);
        self::assertSame(430, $this->wallet($token)['balance']);
    }

    public function testSharingTheLinkPaysAtMostOnceAWeek(): void
    {
        $token = $this->loginNamed();

        $data = $this->api('POST', '/api/me/wallet/share', $token);
        self::assertSame(200, $this->httpStatus(), json_encode($data));
        self::assertSame([50, 1050], [$data['credited'], $data['wallet']['balance']]);
        $next = $data['wallet']['share']['availableAt'];
        self::assertNotNull($next);
        self::assertEqualsWithDelta($this->clock->now()->getTimestamp() + 7 * 86400, (new \DateTimeImmutable($next))->getTimestamp(), 2);

        // Le même jour : rien
        $data = $this->api('POST', '/api/me/wallet/share', $token);
        self::assertSame([0, 1050, $next], [$data['credited'], $data['wallet']['balance'], $data['wallet']['share']['availableAt']]);

        // Une semaine plus tard : de nouveau
        $this->em()->getConnection()->executeStatement("UPDATE coin_movements SET created_at = DATE_SUB(created_at, INTERVAL 7 DAY) WHERE reason = 'share'");
        $data = $this->api('POST', '/api/me/wallet/share', $token);
        self::assertSame([50, 1100], [$data['credited'], $data['wallet']['balance']]);
        // (le premier partage a été reculé d'une semaine : il passe avant le bonus de bienvenue)
        self::assertSame(['share', 'welcome', 'share'], array_column($data['wallet']['movements'], 'reason'));
    }

    public function testTheOwnerTunesTheAmounts(): void
    {
        $owner = $this->ownerToken();
        $data = $this->adminApi('PATCH', '/api/admin/settings', $owner, ['coins' => ['welcomeBonus' => 500, 'purchasePercent' => 5, 'shareBonus' => 0]]);
        self::assertSame(200, $this->httpStatus(), json_encode($data));
        self::assertSame(
            ['valueFcfa' => 2, 'welcomeBonus' => 500, 'purchasePercent' => 5, 'referralSignupBonus' => 50, 'referralPurchaseBonus' => 250, 'shareBonus' => 0, 'shareEveryDays' => 7],
            $this->getJson('/api/settings/public')['coins'],
        );

        $login = $this->login();
        self::assertSame(500, $login['user']['coins']);
        // Bonus de partage coupé : rien, pas de date à attendre
        $data = $this->api('POST', '/api/me/wallet/share', $login['token']);
        self::assertSame([0, null], [$data['credited'], $data['wallet']['share']['availableAt']]);

        // Valeurs refusées, rien n'est enregistré
        foreach ([['purchasePercent' => 80], ['welcomeBonus' => -1], ['shareBonus' => 'beaucoup']] as $coins) {
            $data = $this->adminApi('PATCH', '/api/admin/settings', $owner, ['coins' => $coins]);
            self::assertSame([422, 'VALIDATION_ERROR'], [$this->httpStatus(), $data['code']], json_encode($coins));
            self::assertArrayHasKey('coins.' . array_key_first($coins), $data['details']);
        }
        self::assertSame(5, $this->getJson('/api/settings/public')['coins']['purchasePercent']);

        // Un vendeur ne règle rien
        $this->adminApi('PATCH', '/api/admin/settings', $this->sellerToken('Yaoundé'), ['coins' => ['welcomeBonus' => 5]]);
        self::assertSame(403, $this->httpStatus());
    }
}
