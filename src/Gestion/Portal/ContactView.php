<?php

namespace App\Gestion\Portal;

use App\Entity\GestionContact;
use App\Entity\GestionPayment;
use App\Gestion\ContactBook;
use App\Gestion\ContactNormalizer;
use App\Media\PrivateMediaStorage;

/** Fiche à jour, avec les liens signés des preuves : vue de la caisse et de l'administration, ou vue du fournisseur ou partenaire. */
final class ContactView
{
    public function __construct(
        private readonly ContactBook $book,
        private readonly PrivateMediaStorage $storage,
    ) {}

    /** @return array<string, mixed> */
    public function staff(GestionContact $contact): array
    {
        ['debts' => $debts, 'payments' => $payments, 'account' => $account] = $this->book->accounts([$contact])[(int) $contact->getId()];

        return ContactNormalizer::detail($contact, $debts, $payments, $account, $this->proofUrl(...));
    }

    /** @return array<string, mixed> */
    public function pro(GestionContact $contact): array
    {
        ['debts' => $debts, 'payments' => $payments, 'account' => $account] = $this->book->accounts([$contact])[(int) $contact->getId()];

        return PortalNormalizer::detail($contact, $debts, $payments, $account, $this->proofUrl(...));
    }

    /**
     * @param list<GestionContact> $contacts
     *
     * @return list<array<string, mixed>>
     */
    public function proList(array $contacts): array
    {
        $rows = [];
        foreach ($this->book->accounts($contacts) as ['contact' => $contact, 'debts' => $debts, 'payments' => $payments, 'account' => $account]) {
            $rows[] = PortalNormalizer::summary($contact, $account, $debts, $payments);
        }

        return $rows;
    }

    public function proofUrl(GestionPayment $payment): string
    {
        return $this->storage->gestionProofUrl((int) $payment->getId(), $this->book->now());
    }
}
