<?php

namespace App\Gestion;

use App\Entity\Admin;
use App\Entity\GestionContact;
use App\Gestion\Reminder\ContactReminderChannel;
use App\Push\PushMessage;
use App\Push\PushQueue;
use App\Repository\AdminRepository;
use App\Repository\GestionContactRepository;
use App\Repository\GestionEventRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rappel quotidien des échéances (application Gestion, 21/12/2026) : à partir de 7 h (heure du Cameroun), une seule
 * notification par jour : ce qui est en retard, ce qui tombe aujourd'hui et demain, à payer aux fournisseurs et à
 * recevoir des partenaires. Destinataires :
 *  - les caissières, qui paient et encaissent, sur les appareils où l'application Gestion est abonnée ;
 *  - le gérant et le propriétaire, qui suivent, dans les notifications de l'administration (« Gestion de la boutique »).
 *
 * La tâche planifiée peut tourner toutes les heures : avant 7 h, ou une fois le rappel du jour envoyé, elle ne fait
 * rien. L'envoi est noté dans l'historique de la Gestion (c'est aussi ce qui évite un second envoi le même jour).
 * Les fiches « Lui envoyer un rappel » sont passées au canal de rappel (rien n'est envoyé tant qu'il n'est pas branché).
 */
final class DueNotifier
{
    public const SEND_FROM_HOUR = 7;
    public const ACTION = 'dues.notified';
    /** Type de la notification de l'administration (src/pwa/pushPayload.ts du site). */
    public const ADMIN_PUSH_TYPE = 'gestion_dues';
    public const ADMIN_URL = '/admin/gestion';
    private const TTL = 43200;

    public function __construct(
        private readonly ContactBook $book,
        private readonly GestionContactRepository $contacts,
        private readonly GestionEventRepository $events,
        private readonly AdminRepository $admins,
        private readonly PushQueue $push,
        private readonly GestionJournal $journal,
        private readonly ContactReminderChannel $reminders,
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * @return array{status: 'too-early'|'already-sent'|'nothing'|'sent', today: string, title?: string, body?: string, devices?: int, recipients?: int, cashierDevices?: int, adminDevices?: int, reminders: array{ready: int, sent: int, enabled: bool}}
     */
    public function run(bool $force = false, bool $dryRun = false): array
    {
        $zone = new \DateTimeZone(GestionPeriod::TIMEZONE);
        $local = $this->book->now()->setTimezone($zone);
        $today = $local->format('Y-m-d');
        $result = ['status' => 'nothing', 'today' => $today, 'reminders' => ['ready' => 0, 'sent' => 0, 'enabled' => $this->reminders->isEnabled()]];
        if (!$force && (int) $local->format('G') < self::SEND_FROM_HOUR) {
            return ['status' => 'too-early'] + $result;
        }
        $startOfDay = $local->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'));
        if (!$force && $this->events->countSince(self::ACTION, $startOfDay) > 0) {
            return ['status' => 'already-sent'] + $result;
        }

        $tomorrow = $local->modify('+1 day')->format('Y-m-d');
        $buckets = ['overdue' => [], 'today' => [], 'tomorrow' => []];
        $reminders = [];
        foreach ($this->book->accounts($this->contacts->ofKind(null)) as ['contact' => $contact, 'account' => $account]) {
            if (!$contact->isActive()) {
                continue;
            }
            foreach ($account['dues'] as $due) {
                if ($due['remaining'] <= 0) {
                    continue;
                }
                $bucket = $due['dueOn'] < $today ? 'overdue' : ($due['dueOn'] === $today ? 'today' : ($due['dueOn'] === $tomorrow ? 'tomorrow' : null));
                if ($bucket === null) {
                    continue;
                }
                $buckets[$bucket][] = ['contact' => $contact, 'remaining' => (int) $due['remaining']];
                if ($bucket !== 'overdue' && $contact->wantsReminders()) {
                    $reminders[(int) $contact->getId()]['contact'] = $contact;
                    $reminders[(int) $contact->getId()]['dues'][] = ['dueOn' => $due['dueOn'], 'remaining' => (int) $due['remaining'], 'debtLabel' => (string) $due['debtLabel']];
                }
            }
        }

        $sentences = array_filter([
            self::sentence('Aujourd’hui', $buckets['today']),
            self::sentence('En retard', $buckets['overdue']),
            self::sentence('Demain', $buckets['tomorrow']),
        ]);
        $result['reminders']['ready'] = \count($reminders);
        if ($sentences === []) {
            return $result;
        }
        $title = $buckets['today'] !== [] ? 'Échéances d’aujourd’hui' : ($buckets['overdue'] !== [] ? 'Échéances en retard' : 'Échéances de demain');
        $body = mb_substr(implode(' ', $sentences), 0, 230);
        $ids = static fn (array $admins) => array_map(static fn (Admin $admin) => (int) $admin->getId(), $admins);
        $cashiers = $ids($this->admins->findBy(['role' => Admin::ROLE_CASHIER, 'isActive' => true]));
        $managers = $ids($this->admins->findBy(['role' => [Admin::ROLE_OWNER, Admin::ROLE_MANAGER], 'isActive' => true]));
        $result = ['status' => 'sent', 'title' => $title, 'body' => $body, 'recipients' => \count($cashiers) + \count($managers)] + $result;
        if ($dryRun) {
            $cashierDevices = $this->push->countGestion($cashiers);
            $adminDevices = $this->push->countAdmins($managers);

            return ['devices' => $cashierDevices + $adminDevices, 'cashierDevices' => $cashierDevices, 'adminDevices' => $adminDevices] + $result;
        }

        // La caissière arrive sur la liste qui demande d'agir (à payer d'abord), l'administration sur « Gestion de la boutique »
        $due = array_merge($buckets['today'], $buckets['overdue'], $buckets['tomorrow']);
        $pays = array_filter($due, static fn (array $item) => $item['contact']->getKind() === GestionContact::KIND_SUPPLIER) !== [];
        $cashierDevices = $this->push->toGestion($cashiers, new PushMessage('gestion.dues', $title, $body, $pays ? '/gestion/fournisseurs' : '/gestion/partenaires', tag: 'gestion-echeances', ttl: self::TTL));
        $adminDevices = $this->push->toAdmins($managers, new PushMessage(self::ADMIN_PUSH_TYPE, $title, $body, self::ADMIN_URL, tag: 'gestion-echeances', ttl: self::TTL));
        $devices = $cashierDevices + $adminDevices;
        foreach ($reminders as ['contact' => $contact, 'dues' => $dues]) {
            if ($this->reminders->remind($contact, $dues)) {
                ++$result['reminders']['sent'];
            }
        }
        $this->journal->record(null, self::ACTION, sprintf(
            'Rappel des échéances %s : %s',
            $devices > 0 ? sprintf('envoyé sur %d appareil%s', $devices, $devices > 1 ? 's' : '') : 'préparé (aucun appareil n’a activé les notifications)',
            $body,
        ));
        $this->em->flush();

        return ['devices' => $devices, 'cashierDevices' => $cashierDevices, 'adminDevices' => $adminDevices] + $result;
    }

    /**
     * « Aujourd'hui : 350 000 FCFA à payer (Ets Kamga) et 150 000 FCFA à recevoir (2 partenaires). »
     *
     * @param list<array{contact: GestionContact, remaining: int}> $items
     */
    private static function sentence(string $when, array $items): ?string
    {
        if ($items === []) {
            return null;
        }
        $parts = [];
        foreach ([GestionContact::KIND_SUPPLIER => ['à payer', 'fournisseurs'], GestionContact::KIND_PARTNER => ['à recevoir', 'partenaires']] as $kind => [$verb, $plural]) {
            $mine = array_values(array_filter($items, static fn (array $item) => $item['contact']->getKind() === $kind));
            if ($mine === []) {
                continue;
            }
            $total = array_sum(array_column($mine, 'remaining'));
            $names = array_values(array_unique(array_map(static fn (array $item) => $item['contact']->getName(), $mine)));
            $who = \count($names) === 1 ? $names[0] : sprintf('%d %s', \count($names), $plural);
            $parts[] = sprintf('%s %s (%s)', GestionJournal::fcfa($total), $verb, $who);
        }

        return $parts === [] ? null : sprintf('%s : %s.', $when, implode(' et ', $parts));
    }
}
