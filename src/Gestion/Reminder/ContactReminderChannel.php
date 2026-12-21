<?php

namespace App\Gestion\Reminder;

use App\Entity\GestionContact;

/**
 * Rappel envoyé à un fournisseur ou à une boutique partenaire avant son échéance (fiche « Lui envoyer un rappel »).
 *
 * Le moyen d'envoi (e-mail, SMS, WhatsApp) n'est pas encore choisi : seule NullContactReminderChannel existe et
 * n'envoie rien. Pour brancher un vrai envoi, créer une seconde classe qui implémente cette interface et la déclarer
 * dans config/services.yaml (App\Gestion\Reminder\ContactReminderChannel: '@App\Gestion\Reminder\MonEnvoi').
 */
interface ContactReminderChannel
{
    /** Le canal peut-il réellement envoyer (false tant que rien n'est branché) ? */
    public function isEnabled(): bool;

    /**
     * Envoie le rappel. `$dues` : échéances concernées, `[{dueOn, remaining, debtLabel}]`.
     *
     * @param list<array{dueOn: string, remaining: int, debtLabel: string}> $dues
     *
     * @return bool true si le rappel est parti
     */
    public function remind(GestionContact $contact, array $dues): bool;
}
