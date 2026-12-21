<?php

namespace App\Command;

use App\Gestion\DueNotifier;
use App\Push\PushSender;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * Tâche planifiée (cPanel, toutes les heures) : rappel des échéances des fournisseurs et des boutiques partenaires aux
 * caissières (application Gestion), au gérant et au propriétaire (administration). Un seul envoi par jour, à partir de
 * 7 h (heure du Cameroun).
 *
 *     php bin/console app:gestion:echeances            # passage normal
 *     php bin/console app:gestion:echeances --dry-run  # montre le message, n'envoie rien
 *     php bin/console app:gestion:echeances --force    # renvoie même avant 7 h ou si c'est déjà fait aujourd'hui
 */
#[AsCommand(name: 'app:gestion:echeances', description: 'Rappelle chaque jour aux caissières, au gérant et au propriétaire les échéances des fournisseurs et partenaires (application Gestion).')]
final class GestionDuesCommand extends Command
{
    public function __construct(
        private readonly DueNotifier $notifier,
        private readonly LockFactory $locks,
        private readonly PushSender $push,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Montre le message sans rien envoyer')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Envoie même avant 7 h ou si le rappel du jour est déjà parti');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $lock = $this->locks->createLock('gestion-dues', 300);
        if (!$lock->acquire()) {
            $io->note('Un autre passage est en cours.');

            return Command::SUCCESS;
        }
        try {
            $dryRun = (bool) $input->getOption('dry-run');
            $result = $this->notifier->run((bool) $input->getOption('force'), $dryRun);
        } finally {
            $lock->release();
        }

        $reminders = $result['reminders'];
        $remindersNote = $reminders['ready'] > 0
            ? sprintf(' Rappels aux fournisseurs et partenaires : %d prêt(s), %d envoyé(s)%s.', $reminders['ready'], $reminders['sent'], $reminders['enabled'] ? '' : ' (aucun moyen d’envoi branché)')
            : '';
        match ($result['status']) {
            'too-early'    => $io->note(sprintf('Avant %d h (heure du Cameroun) : rien à faire.', DueNotifier::SEND_FROM_HOUR)),
            'already-sent' => $io->note(sprintf('Le rappel du %s est déjà parti.', $result['today'])),
            'nothing'      => $io->success('Aucune échéance en retard, aujourd’hui ni demain.' . $remindersNote),
            default        => $io->success(sprintf(
                '%s%s — %s (%d destinataire(s), %d appareil(s) : %d caisse, %d administration%s).%s',
                $dryRun ? '[essai, rien envoyé] ' : '',
                $result['title'] ?? '',
                $result['body'] ?? '',
                $result['recipients'] ?? 0,
                $result['devices'] ?? 0,
                $result['cashierDevices'] ?? 0,
                $result['adminDevices'] ?? 0,
                !$dryRun && ($result['devices'] ?? 0) > 0 ? sprintf(', %d notification(s) envoyée(s)', $this->push->sendDue(200, 40.0)['sent']) : '',
                $remindersNote,
            )),
        };

        return Command::SUCCESS;
    }
}
