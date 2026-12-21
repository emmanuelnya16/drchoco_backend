<?php

namespace App\Gestion\Reminder;

use App\Entity\GestionContact;

/** Aucun moyen d'envoi branché : les rappels aux fournisseurs et partenaires sont comptés, jamais envoyés. */
final class NullContactReminderChannel implements ContactReminderChannel
{
    public function isEnabled(): bool
    {
        return false;
    }

    public function remind(GestionContact $contact, array $dues): bool
    {
        return false;
    }
}
