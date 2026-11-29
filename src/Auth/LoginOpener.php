<?php

namespace App\Auth;

use App\Api\ApiException;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Auth\RefreshTokenService;
use App\Wallet\CoinWallet;
use App\Wallet\ReferralCodes;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Fin commune des deux connexions du client (code SMS, WhatsApp) : compte créé à la première connexion (avec les MALOWS
 * de bienvenue, App\Wallet\CoinWallet ; rattaché à son parrain s'il arrive par un lien de parrainage), jeton d'accès
 * (JWT lexik, configuration inchangée) et session longue (cookie httpOnly, 90 jours).
 *
 * À appeler dans la transaction de l'appelant, après avoir marqué son code ou sa demande comme utilisé : si l'ouverture
 * échoue (panne de la base…), l'appelant annule tout et le client peut recommencer.
 */
final class LoginOpener
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $em,
        private readonly RefreshTokenService $refreshTokens,
        private readonly CoinWallet $wallet,
        private readonly ReferralCodes $referralCodes,
    ) {}

    /**
     * `$referralCode` : code du lien de parrainage par lequel le client est arrivé ; pris en compte seulement à la
     * création du compte (un code inconnu est ignoré sans erreur).
     *
     * @return array{user: User, isNewUser: bool, welcomeCoins: int, accessToken: string, cookie: Cookie}
     *
     * @throws ApiException 403 ACCOUNT_BLOCKED (rien n'est encore écrit pour la session)
     */
    public function open(string $phone, \DateTimeImmutable $now, Request $request, ?string $referralCode = null): array
    {
        $user = $this->users->findByPhone($phone);
        $isNewUser = false;
        $welcomeCoins = 0;
        $referrer = null;
        if ($user === null) {
            $user = (new User($now))->setPhone($phone);
            $referrer = $this->referralCodes->findReferrer($referralCode);
            $user->setReferredBy($referrer);
            $this->em->persist($user);
            $isNewUser = true;
            $welcomeCoins = $this->wallet->grantWelcome($user, $now);
        } elseif ($user->isBlocked()) {
            throw self::blocked();
        }

        $user->setLastLoginAt($now);
        $this->em->flush(); // un nouveau compte reçoit ici son identifiant, nécessaire au JWT et à la session
        if ($referrer !== null) {
            $this->wallet->rewardReferralSignup($referrer, $user, $now);
        }

        $accessToken = $this->refreshTokens->createAccessToken($user);
        $session = $this->refreshTokens->createForUser($user, $request);

        return ['user' => $user, 'isNewUser' => $isNewUser, 'welcomeCoins' => $welcomeCoins, 'accessToken' => $accessToken, 'cookie' => $session['cookie']];
    }

    public static function blocked(): ApiException
    {
        return new ApiException(403, 'ACCOUNT_BLOCKED', 'Ce compte est suspendu. Contactez la boutique sur WhatsApp.');
    }
}
