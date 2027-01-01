<?php

namespace App\Gestion\Portal;

use App\Entity\GestionContact;
use App\Entity\GestionDebt;
use App\Entity\GestionPayment;
use App\Gestion\ContactBook;
use App\Gestion\GestionJournal;
use App\Gestion\GestionPeriod;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Espace fournisseurs et partenaires (01/01/2027) : une marchandise ou un versement de DR Choco qui attend la réponse du
 * fournisseur ou partenaire depuis 3 jours → un seul rappel (notification sur son téléphone), entre 7 h et 20 h (heure du
 * Cameroun). Passé par la tâche planifiée des échéances (app:gestion:echeances, toutes les heures).
 */
final class ConfirmationReminder
{
    public const FROM_HOUR = 7;
    public const UNTIL_HOUR = 20;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ContactBook $book,
        private readonly PortalNotifier $notifier,
        private readonly GestionJournal $journal,
    ) {}

    /** @return array{status: 'quiet'|'nothing'|'sent', contacts: int, items: int, devices: int} */
    public function run(bool $dryRun = false): array
    {
        $now = $this->book->now();
        $hour = (int) $now->setTimezone(new \DateTimeZone(GestionPeriod::TIMEZONE))->format('G');
        if ($hour < self::FROM_HOUR || $hour >= self::UNTIL_HOUR) {
            return ['status' => 'quiet', 'contacts' => 0, 'items' => 0, 'devices' => 0];
        }
        $limit = $now->modify(sprintf('-%d days', Confirmation::REMIND_AFTER_DAYS));
        /** @var array<int, array{contact: GestionContact, debts: list<GestionDebt>, payments: list<GestionPayment>}> $byContact */
        $byContact = [];
        foreach ([GestionDebt::class, GestionPayment::class] as $class) {
            $qb = $this->em->createQueryBuilder()
                ->select('i', 'c')->from($class, 'i')->join('i.contact', 'c')
                ->where('i.confirmation = :pending')->andWhere('i.confirmationRequestedAt <= :limit')
                ->andWhere('i.confirmationRemindedAt IS NULL')->andWhere('i.cancelledAt IS NULL')
                ->andWhere('c.portalPhone IS NOT NULL')
                ->setParameter('pending', Confirmation::PENDING)->setParameter('limit', $limit)
                ->orderBy('i.id', 'ASC');
            if ($class === GestionPayment::class) {
                $qb->andWhere('i.origin = :shop')->setParameter('shop', GestionPayment::ORIGIN_SHOP);
            }
            foreach ($qb->getQuery()->getResult() as $item) {
                $id = (int) $item->getContact()->getId();
                $byContact[$id] ??= ['contact' => $item->getContact(), 'debts' => [], 'payments' => []];
                $byContact[$id][$item instanceof GestionDebt ? 'debts' : 'payments'][] = $item;
            }
        }
        if ($byContact === []) {
            return ['status' => 'nothing', 'contacts' => 0, 'items' => 0, 'devices' => 0];
        }

        $items = 0;
        $devices = 0;
        foreach ($byContact as ['contact' => $contact, 'debts' => $debts, 'payments' => $payments]) {
            $parts = [];
            foreach ($debts as $debt) {
                $parts[] = sprintf('marchandise « %s » (%s)', $debt->getLabel(), GestionJournal::fcfa($debt->getAmount()));
            }
            foreach ($payments as $payment) {
                $parts[] = sprintf('versement de %s du %s', GestionJournal::fcfa($payment->getAmount()), $payment->getPaidOn()->format('d/m/Y'));
            }
            $count = \count($parts);
            $items += $count;
            if ($dryRun) {
                continue;
            }
            foreach ([...$debts, ...$payments] as $item) {
                $item->markConfirmationReminded($now);
            }
            $this->journal->record(null, 'contact.confirm_reminded', sprintf('Rappel envoyé à %s : %d élément(s) à confirmer depuis %d jours', $contact->getName(), $count, Confirmation::REMIND_AFTER_DAYS), $contact->getId(), null, 'Rappel automatique');
            $this->em->flush();
            $devices += $this->notifier->toContact(
                $contact,
                $count > 1 ? sprintf('%d confirmations attendues par DR Choco', $count) : 'Une confirmation attendue par DR Choco',
                ucfirst(implode(', ', $parts)) . ' : merci de répondre dans votre espace.',
            );
        }

        return ['status' => 'sent', 'contacts' => \count($byContact), 'items' => $items, 'devices' => $devices];
    }
}
