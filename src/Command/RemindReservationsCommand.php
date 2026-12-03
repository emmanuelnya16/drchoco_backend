<?php

namespace App\Command;

use App\Push\PushSender;
use App\Repository\ReservationRepository;
use App\Reservation\ReservationLifecycle;
use App\Reservation\ReservationNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * Tâche planifiée (cPanel, toutes les 15 minutes) : rappel aux clients dont la réservation expire dans moins
 * de 2 h sans paiement, une seule fois par réservation (notification push « bientôt expirée », envoyée aussitôt).
 * Acomptes (02/12/2026) : même rappel 2 h avant la date limite du reste, et un rappel du reste 2 jours avant.
 *
 *     php bin/console app:reservations:remind
 */
#[AsCommand(name: 'app:reservations:remind', description: 'Rappelle les réservations non payées qui expirent dans moins de 2 h, et les restes dus dans moins de 2 jours.')]
final class RemindReservationsCommand extends Command
{
    /** Rappel du reste après l'acompte : 2 jours avant la date limite. */
    public const BALANCE_REMINDER_HOURS = 48;

    public function __construct(
        private readonly ReservationRepository $reservations,
        private readonly ReservationLifecycle $lifecycle,
        private readonly ReservationNotifier $notifier,
        private readonly EntityManagerInterface $em,
        private readonly LockFactory $locks,
        private readonly PushSender $push,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $lock = $this->locks->createLock('reservations-remind', 300);
        if (!$lock->acquire()) {
            $io->note('Un autre passage est en cours.');

            return Command::SUCCESS;
        }
        try {
            $now = $this->lifecycle->now();
            $due = $this->reservations->dueForReminder($now, $now->modify('+2 hours'));
            // Reste après l'acompte : rappel 2 jours avant (au-delà des 2 dernières heures, qui ont le rappel ci-dessus)
            $balances = $this->reservations->dueForBalanceReminder($now->modify('+2 hours'), $now->modify(sprintf('+%d hours', self::BALANCE_REMINDER_HOURS)));
            // Enregistrés AVANT la mise en file : un passage interrompu ne rappelle jamais deux fois
            foreach ($due as $reservation) {
                $reservation->setExpiringNotifiedAt($now);
            }
            foreach ($balances as $reservation) {
                $reservation->setBalanceRemindedAt($now);
            }
            $this->em->flush();
            foreach ($due as $reservation) {
                $this->notifier->expiringSoon($reservation);
            }
            foreach ($balances as $reservation) {
                $this->notifier->balanceDueSoon($reservation);
            }
        } finally {
            $lock->release();
        }
        $count = \count($due) + \count($balances);
        $sent = $count > 0 ? $this->push->sendDue(200, 40.0)['sent'] : 0;
        $io->success(sprintf('%d rappel(s), %d notification(s) envoyée(s).', $count, $sent));

        return Command::SUCCESS;
    }
}
