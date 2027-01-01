<?php

namespace App\Gestion\Portal;

use App\Entity\Admin;
use App\Entity\GestionContact;
use App\Entity\User;
use App\Push\PushMessage;
use App\Push\PushQueue;
use App\Repository\AdminRepository;
use App\Repository\UserRepository;

/**
 * Notifications de l'espace fournisseurs et partenaires (01/01/2027), toutes gratuites (notifications push) :
 *  - au fournisseur ou au partenaire, sur les appareils où il a activé les notifications de drchoco.com (compte client
 *    de son numéro) : quelque chose à confirmer, une réponse de DR Choco, un rappel ;
 *  - aux caissières, dans l'application Gestion : une réponse, un versement envoyé par un partenaire ;
 *  - au gérant et au propriétaire, dans l'administration : seulement ce qui est contesté.
 */
final class PortalNotifier
{
    /** Types attendus par les services workers (src/pwa/pushPayload.ts du site ; l'application Gestion accepte tout). */
    public const CONTACT_PUSH_TYPE = 'pro_update';
    public const CASHIER_PUSH_TYPE = 'gestion.pro';
    public const ADMIN_PUSH_TYPE = 'gestion_alert';

    public function __construct(
        private readonly PushQueue $push,
        private readonly UserRepository $users,
        private readonly AdminRepository $admins,
    ) {}

    /** Compte client du numéro qui ouvre l'espace (null : il ne s'est encore jamais connecté). */
    public function userOf(GestionContact $contact): ?User
    {
        $phone = $contact->getPortalPhone();

        return $phone !== null ? $this->users->findOneBy(['phone' => $phone]) : null;
    }

    public function toContact(GestionContact $contact, string $title, string $body): int
    {
        $user = $this->userOf($contact);
        if ($user === null) {
            return 0;
        }

        return $this->push->toUser($user, new PushMessage(self::CONTACT_PUSH_TYPE, $title, self::cut($body), '/espace-pro/' . $contact->getId(), tag: 'pro-' . $contact->getId()));
    }

    public function toCashiers(GestionContact $contact, string $title, string $body): int
    {
        $ids = array_map(static fn (Admin $a) => (int) $a->getId(), $this->admins->findBy(['role' => Admin::ROLE_CASHIER, 'isActive' => true]));
        $path = ($contact->isSupplier() ? '/gestion/fournisseurs/' : '/gestion/partenaires/') . $contact->getId();

        return $ids === [] ? 0 : $this->push->toGestion($ids, new PushMessage(self::CASHIER_PUSH_TYPE, $title, self::cut($body), $path, tag: 'gestion-pro-' . $contact->getId()));
    }

    public function toManagers(GestionContact $contact, string $title, string $body): int
    {
        $ids = array_map(static fn (Admin $a) => (int) $a->getId(), $this->admins->findBy(['role' => [Admin::ROLE_OWNER, Admin::ROLE_MANAGER], 'isActive' => true]));
        $path = ($contact->isSupplier() ? '/admin/gestion/fournisseurs/' : '/admin/gestion/partenaires/') . $contact->getId();

        return $ids === [] ? 0 : $this->push->toAdmins($ids, new PushMessage(self::ADMIN_PUSH_TYPE, $title, self::cut($body), $path, tag: 'gestion-alerte-' . $contact->getId()));
    }

    private static function cut(string $body): string
    {
        return mb_strlen($body) > 230 ? mb_substr($body, 0, 229) . '…' : $body;
    }
}
