<?php

namespace App\Wallet;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Code de parrainage du client (lien https://drchoco.com/?parrain=CODE) : 6 caractères sans I, O, 0 ni 1, pour qu'il
 * se lise et se recopie sans erreur. Créé une seule fois, à la première ouverture du portefeuille : deux ouvertures
 * simultanées ne peuvent pas donner deux codes différents (le lien déjà partagé resterait sans effet).
 */
final class ReferralCodes
{
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    public const LENGTH = 6;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
    ) {}

    /** Code du client, créé au besoin. */
    public function ensure(User $user): string
    {
        if ($user->getReferralCode() !== null) {
            return $user->getReferralCode();
        }

        $connection = $this->em->getConnection();
        for ($attempt = 0; $attempt < 8; ++$attempt) {
            try {
                $connection->executeStatement('UPDATE users SET referral_code = ? WHERE id = ? AND referral_code IS NULL', [self::generate(), $user->getId()]);
                break;
            } catch (UniqueConstraintViolationException) {
                // code déjà pris par un autre client : on en tire un autre
            }
        }
        $this->em->refresh($user);

        return $user->getReferralCode() ?? throw new \RuntimeException('Code de parrainage non créé.');
    }

    /** Parrain d'un code saisi (casse et espaces ignorés), ou null si le code n'existe pas. */
    public function findReferrer(?string $code): ?User
    {
        $code = self::normalize($code);

        return $code === null ? null : $this->users->findOneBy(['referralCode' => $code]);
    }

    /** Code au bon format (majuscules, 6 caractères de l'alphabet), ou null. */
    public static function normalize(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }
        $code = strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');

        return preg_match('/^[' . self::ALPHABET . ']{' . self::LENGTH . '}\z/', $code) === 1 ? $code : null;
    }

    private static function generate(): string
    {
        $code = '';
        for ($i = 0; $i < self::LENGTH; ++$i) {
            $code .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
