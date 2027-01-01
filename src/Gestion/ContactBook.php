<?php

namespace App\Gestion;

use App\Account\PhoneNumber;
use App\Account\TextInput;
use App\Api\ApiDate;
use App\Api\ApiException;
use App\Entity\Admin;
use App\Entity\GestionContact;
use App\Entity\GestionDebt;
use App\Entity\GestionInstallment;
use App\Entity\GestionPayment;
use App\Gestion\Portal\PortalNotifier;
use App\Gestion\Portal\ReceiptNumbers;
use App\Repository\GestionDebtRepository;
use App\Repository\GestionPaymentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Fournisseurs et boutiques partenaires (application Gestion, 21/12/2026) : fiches, marchandises avec leurs échéances,
 * versements, annulations. Enregistré par la caissière ; l’administration consulte.
 *
 * Contrôles :
 *  - fiche : nom (2 à 120 caractères), téléphone et e-mail facultatifs (un fournisseur peut être à l'étranger : tout
 *    numéro de 6 à 20 chiffres est accepté, un mobile camerounais est écrit +2376…), note de 500 caractères au plus ;
 *  - marchandise : libellé (2 à 160 caractères), montant (1 à 2 000 000 000 FCFA), jour (ni dans le futur, ni plus
 *    de 10 ans en arrière), 1 à 24 échéances dont la somme fait exactement le montant, jamais avant le jour de la
 *    marchandise ;
 *  - versement : montant, jour (pas dans le futur), moyen (espèces, Orange Money, MTN MoMo, virement, autre), note
 *    facultative ; au-delà du reste dû, il faut le confirmer (`allowAdvance`) : une faute de frappe (2 000 000 au lieu
 *    de 200 000) ne passe pas sans le voir ;
 *  - annulation (marchandise ou versement) : motif de 3 à 200 caractères ; rien n'est jamais effacé.
 *
 * Espace en ligne (01/01/2027) : si la fiche a un accès, la marchandise est « à confirmer » par le fournisseur ou le
 * partenaire, et un versement à un fournisseur aussi (« J'ai reçu ») ; il est prévenu sur son téléphone. Un versement
 * reçu d'un partenaire a tout de suite son reçu numéroté.
 */
final class ContactBook
{
    public const MAX_AMOUNT = 2_000_000_000;
    public const MAX_INSTALLMENTS = 24;
    private const MAX_YEARS_BACK = 10;
    private const METHOD_LABELS = [
        GestionPayment::METHOD_CASH   => 'espèces',
        GestionPayment::METHOD_ORANGE => 'Orange Money',
        GestionPayment::METHOD_MTN    => 'MTN MoMo',
        GestionPayment::METHOD_BANK   => 'virement',
        GestionPayment::METHOD_OTHER  => 'autre moyen',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GestionDebtRepository $debts,
        private readonly GestionPaymentRepository $payments,
        private readonly GestionJournal $journal,
        private readonly ClockInterface $clock,
        private readonly ReceiptNumbers $receipts,
        private readonly PortalNotifier $portalNotifier,
    ) {}

    public function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }

    /** Jour du Cameroun, AAAA-MM-JJ. */
    public function today(): string
    {
        return $this->now()->setTimezone(new \DateTimeZone(GestionPeriod::TIMEZONE))->format('Y-m-d');
    }

    // ── Comptes ─────────────────────────────────────────────────────────────

    /**
     * Compte de chaque fiche donnée (une lecture pour toutes).
     *
     * @param list<GestionContact> $contacts
     *
     * @return array<int, array{contact: GestionContact, debts: list<GestionDebt>, payments: list<GestionPayment>, account: array<string, mixed>}>
     */
    public function accounts(array $contacts): array
    {
        $today = $this->today();
        $debtsBy = [];
        foreach ($this->debts->forContacts($contacts) as $debt) {
            $debtsBy[(int) $debt->getContact()->getId()][] = $debt;
        }
        $paymentsBy = [];
        foreach ($this->payments->forContacts($contacts) as $payment) {
            $paymentsBy[(int) $payment->getContact()->getId()][] = $payment;
        }
        $result = [];
        foreach ($contacts as $contact) {
            $id = (int) $contact->getId();
            $debts = $debtsBy[$id] ?? [];
            $payments = $paymentsBy[$id] ?? [];
            $result[$id] = ['contact' => $contact, 'debts' => $debts, 'payments' => $payments, 'account' => Ledger::account($debts, $payments, $today)];
        }

        return $result;
    }

    // ── Fiches ──────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $body */
    public function create(Admin $actor, array $body): GestionContact
    {
        $errors = [];
        $kind = $body['kind'] ?? null;
        if (!\is_string($kind) || !\in_array($kind, GestionContact::KINDS, true)) {
            $errors['kind'] = 'Choisissez : fournisseur ou boutique partenaire.';
        }
        $fields = $this->contactFields($body, true, $errors);
        if ($errors !== []) {
            throw ApiException::validation($errors, (string) reset($errors));
        }
        $contact = new GestionContact((string) $kind, (string) $fields['name'], $this->now());
        $this->apply($contact, $fields);
        $this->em->persist($contact);
        $this->em->flush();
        $this->journal->record($actor, 'contact.created', sprintf('Nouvelle fiche %s : %s', Ledger::kindLabel($contact->getKind()), $contact->getName()), $contact->getId());
        $this->em->flush();

        return $contact;
    }

    /** @param array<string, mixed> $body */
    public function update(Admin $actor, GestionContact $contact, array $body): GestionContact
    {
        $errors = [];
        $fields = $this->contactFields($body, false, $errors);
        if (\array_key_exists('active', $body) && !\is_bool($body['active'])) {
            $errors['active'] = 'Statut invalide.';
        }
        if ($errors !== []) {
            throw ApiException::validation($errors, (string) reset($errors));
        }
        $wasActive = $contact->isActive();
        $this->apply($contact, $fields);
        if (\is_bool($body['active'] ?? null)) {
            $contact->setActive($body['active']);
        }
        $contact->touch($this->now());
        $label = match (true) {
            $wasActive && !$contact->isActive() => sprintf('Fiche archivée : %s', $contact->getName()),
            !$wasActive && $contact->isActive() => sprintf('Fiche réactivée : %s', $contact->getName()),
            default                             => sprintf('Fiche modifiée : %s', $contact->getName()),
        };
        $this->journal->record($actor, 'contact.updated', $label, $contact->getId());
        $this->em->flush();

        return $contact;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $errors
     *
     * @return array<string, mixed>
     */
    private function contactFields(array $body, bool $creating, array &$errors): array
    {
        $fields = [];
        if ($creating || \array_key_exists('name', $body)) {
            $name = TextInput::clean($body['name'] ?? null);
            if ($name === null || TextInput::length($name) < 2) {
                $errors['name'] = 'Indiquez le nom (2 caractères au moins).';
            } elseif (TextInput::length($name) > 120) {
                $errors['name'] = 'Le nom ne doit pas dépasser 120 caractères.';
            } else {
                $fields['name'] = $name;
            }
        }
        if (\array_key_exists('phone', $body)) {
            $raw = $body['phone'];
            if ($raw === null || (\is_string($raw) && trim($raw) === '')) {
                $fields['phone'] = null;
            } elseif (!\is_string($raw)) {
                $errors['phone'] = 'Numéro de téléphone invalide.';
            } else {
                $digits = (string) preg_replace('/\D/', '', $raw);
                if (\strlen($digits) < 6 || \strlen($digits) > 20 || preg_match('/^[\d\s+().-]+$/', trim($raw)) !== 1) {
                    $errors['phone'] = 'Numéro de téléphone invalide (6 à 20 chiffres).';
                } else {
                    $fields['phone'] = PhoneNumber::normalizeCameroonMobile($raw) ?? (str_starts_with(trim($raw), '+') ? '+' : '') . $digits;
                }
            }
        }
        if (\array_key_exists('email', $body)) {
            $raw = $body['email'];
            if ($raw === null || (\is_string($raw) && trim($raw) === '')) {
                $fields['email'] = null;
            } elseif (!\is_string($raw) || filter_var(trim($raw), FILTER_VALIDATE_EMAIL) === false || \strlen(trim($raw)) > 180) {
                $errors['email'] = 'Indiquez une adresse e-mail valide.';
            } else {
                $fields['email'] = mb_strtolower(trim($raw));
            }
        }
        if (\array_key_exists('note', $body)) {
            $note = $body['note'] === null ? null : TextInput::clean($body['note']);
            if ($body['note'] !== null && !\is_string($body['note'])) {
                $errors['note'] = 'Note invalide.';
            } elseif ($note !== null && TextInput::length($note) > 500) {
                $errors['note'] = 'La note ne doit pas dépasser 500 caractères.';
            } else {
                $fields['note'] = $note === '' ? null : $note;
            }
        }
        if (\array_key_exists('remind', $body)) {
            if (!\is_bool($body['remind'])) {
                $errors['remind'] = 'Choix invalide.';
            } else {
                $fields['remind'] = $body['remind'];
            }
        }

        return $fields;
    }

    /** @param array<string, mixed> $fields */
    private function apply(GestionContact $contact, array $fields): void
    {
        if (isset($fields['name'])) {
            $contact->setName($fields['name']);
        }
        if (\array_key_exists('phone', $fields)) {
            $contact->setPhone($fields['phone']);
        }
        if (\array_key_exists('email', $fields)) {
            $contact->setEmail($fields['email']);
        }
        if (\array_key_exists('note', $fields)) {
            $contact->setNote($fields['note']);
        }
        if (\array_key_exists('remind', $fields)) {
            $contact->setRemind($fields['remind']);
        }
    }

    // ── Marchandises ────────────────────────────────────────────────────────

    /** @param array<string, mixed> $body */
    public function addDebt(Admin $actor, GestionContact $contact, array $body): GestionDebt
    {
        $errors = [];
        $label = TextInput::clean($body['label'] ?? null);
        if ($label === null || TextInput::length($label) < 2) {
            $errors['label'] = 'Décrivez la marchandise (2 caractères au moins).';
        } elseif (TextInput::length($label) > 160) {
            $errors['label'] = '160 caractères au plus.';
        }
        $amount = $this->amount($body['amount'] ?? null, 'amount', $errors);
        $takenOn = $this->day($body['takenOn'] ?? null, 'takenOn', $errors, 'Indiquez le jour de la marchandise.');

        $schedule = [];
        $rawInstallments = $body['installments'] ?? null;
        if (!\is_array($rawInstallments) || !array_is_list($rawInstallments) || $rawInstallments === []) {
            $errors['installments'] = 'Indiquez au moins une échéance (date et montant).';
        } elseif (\count($rawInstallments) > self::MAX_INSTALLMENTS) {
            $errors['installments'] = sprintf('%d échéances au plus.', self::MAX_INSTALLMENTS);
        } else {
            foreach ($rawInstallments as $index => $row) {
                $n = $index + 1;
                $rowErrors = [];
                $due = $this->day(\is_array($row) ? ($row['dueOn'] ?? null) : null, "installments.$index.dueOn", $rowErrors, "Échéance $n : indiquez la date.", allowFuture: true);
                $value = $this->amount(\is_array($row) ? ($row['amount'] ?? null) : null, "installments.$index.amount", $rowErrors, "Échéance $n : montant invalide.");
                if ($due !== null && $takenOn !== null && $due < $takenOn) {
                    $rowErrors["installments.$index.dueOn"] = "Échéance $n : pas avant le jour de la marchandise.";
                }
                $errors += $rowErrors;
                if ($rowErrors === [] && $due !== null && $value !== null) {
                    $schedule[] = [$due, $value];
                }
            }
            if ($amount !== null && \count($schedule) === \count($rawInstallments)) {
                $sum = array_sum(array_column($schedule, 1));
                if ($sum !== $amount) {
                    $errors['installments'] = sprintf('La somme des échéances (%s) doit faire le montant (%s).', GestionJournal::fcfa($sum), GestionJournal::fcfa($amount));
                }
            }
        }
        if ($errors !== []) {
            throw ApiException::validation($errors, (string) reset($errors));
        }

        $debt = new GestionDebt($contact, (string) $label, (int) $amount, $takenOn, $this->now(), $actor->getName());
        usort($schedule, static fn (array $a, array $b) => $a[0] <=> $b[0]);
        foreach ($schedule as $position => [$due, $value]) {
            $debt->addInstallment(new GestionInstallment($debt, $due, $value, $position));
        }
        if ($contact->hasPortal()) {
            $debt->requestConfirmation($this->now());
        }
        $this->em->persist($debt);
        $verb = $contact->isSupplier() ? 'prise chez' : 'donnée à';
        $this->journal->record($actor, 'debt.created', sprintf('Marchandise %s %s : %s (%s, %d échéance%s)', $verb, $contact->getName(), $label, GestionJournal::fcfa((int) $amount), \count($schedule), \count($schedule) > 1 ? 's' : ''), $contact->getId(), (int) $amount);
        $this->em->flush();
        if ($debt->isAwaitingConfirmation()) {
            $this->portalNotifier->toContact($contact, 'Marchandise à confirmer', sprintf(
                '%s : %s, %s en %d échéance%s (première le %s). Vérifiez et confirmez dans votre espace DR Choco.',
                $contact->isSupplier() ? 'DR Choco a noté la marchandise prise chez vous' : 'DR Choco a noté la marchandise qu’elle vous a donnée',
                $label,
                GestionJournal::fcfa((int) $amount),
                \count($schedule),
                \count($schedule) > 1 ? 's' : '',
                $schedule[0][0]->format('d/m/Y'),
            ));
        }

        return $debt;
    }

    public function cancelDebt(Admin $actor, GestionDebt $debt, mixed $reason): GestionDebt
    {
        if ($debt->isCancelled()) {
            throw new ApiException(409, 'ALREADY_CANCELLED', 'Cette marchandise est déjà annulée.');
        }
        $debt->cancel($actor->getName(), $this->reason($reason), $this->now());
        $this->journal->record($actor, 'debt.cancelled', sprintf('Marchandise annulée (%s) : %s, %s — motif : %s', $debt->getContact()->getName(), $debt->getLabel(), GestionJournal::fcfa($debt->getAmount()), $debt->getCancelReason()), $debt->getContact()->getId(), $debt->getAmount());
        $this->em->flush();

        return $debt;
    }

    // ── Versements ──────────────────────────────────────────────────────────

    /** @param array<string, mixed> $body */
    public function addPayment(Admin $actor, GestionContact $contact, array $body): GestionPayment
    {
        ['amount' => $amount, 'paidOn' => $paidOn, 'method' => $method, 'note' => $note] = $this->paymentFields($body);

        $account = $this->accounts([$contact])[(int) $contact->getId()]['account'];
        if ($amount > $account['remaining'] && ($body['allowAdvance'] ?? false) !== true) {
            throw new ApiException(422, 'PAYMENT_EXCEEDS_REMAINING', sprintf(
                'Ce versement (%s) dépasse le reste dû (%s). Vérifiez le montant, ou confirmez que c’est une avance.',
                GestionJournal::fcfa($amount),
                GestionJournal::fcfa($account['remaining']),
            ), ['remaining' => $account['remaining']]);
        }

        $payment = new GestionPayment($contact, $amount, $paidOn, $method, $note, $this->now(), $actor->getName());
        if ($contact->isSupplier() && $contact->hasPortal()) {
            $payment->requestConfirmation($this->now());
        }
        $this->em->persist($payment);
        $this->journal->record($actor, 'payment.created', sprintf(
            $contact->isSupplier() ? 'Versement de %s à %s (%s)' : 'Versement de %s reçu de %s (%s)',
            GestionJournal::fcfa($amount),
            $contact->getName(),
            self::METHOD_LABELS[$method],
        ), $contact->getId(), $amount);
        $this->em->flush();
        if (!$contact->isSupplier()) {
            $this->receipts->issue($payment, $this->now()); // DR Choco a reçu l'argent : le reçu part tout de suite
        } elseif ($payment->isAwaitingConfirmation()) {
            $this->portalNotifier->toContact($contact, 'Versement de DR Choco à confirmer', sprintf(
                '%s par %s le %s. Confirmez dans votre espace DR Choco que vous l’avez reçu.',
                GestionJournal::fcfa($amount),
                self::METHOD_LABELS[$method],
                $paidOn->format('d/m/Y'),
            ));
        }

        return $payment;
    }

    /**
     * Montant, jour, moyen et note d'un versement, contrôlés (caisse, et partenaire depuis son espace).
     *
     * @param array<string, mixed> $body
     *
     * @return array{amount: int, paidOn: \DateTimeImmutable, method: string, note: ?string}
     */
    public function paymentFields(array $body): array
    {
        $errors = [];
        $amount = $this->amount($body['amount'] ?? null, 'amount', $errors);
        $paidOn = $this->day($body['paidOn'] ?? null, 'paidOn', $errors, 'Indiquez le jour du versement.');
        $method = $body['method'] ?? null;
        if (!\is_string($method) || !\in_array($method, GestionPayment::METHODS, true)) {
            $errors['method'] = 'Choisissez le moyen de paiement.';
        }
        $note = null;
        if (isset($body['note'])) {
            $note = \is_string($body['note']) ? TextInput::clean($body['note']) : null;
            if (!\is_string($body['note']) || ($note !== null && TextInput::length($note) > 200)) {
                $errors['note'] = 'La note ne doit pas dépasser 200 caractères.';
            }
        }
        if ($errors !== []) {
            throw ApiException::validation($errors, (string) reset($errors));
        }

        return ['amount' => (int) $amount, 'paidOn' => $paidOn, 'method' => (string) $method, 'note' => $note === '' ? null : $note];
    }

    /** Motif d'une contestation ou d'un refus (3 à 300 caractères). */
    public static function disputeNote(mixed $raw, string $message = 'Expliquez en quelques mots (3 à 300 caractères).'): string
    {
        $note = TextInput::clean($raw);
        if ($note === null || TextInput::length($note) < Portal\Confirmation::NOTE_MIN || TextInput::length($note) > Portal\Confirmation::NOTE_MAX) {
            throw ApiException::validation(['note' => $message], $message);
        }

        return $note;
    }

    public function cancelPayment(Admin $actor, GestionPayment $payment, mixed $reason): GestionPayment
    {
        if ($payment->isCancelled()) {
            throw new ApiException(409, 'ALREADY_CANCELLED', 'Ce versement est déjà annulé.');
        }
        $payment->cancel($actor->getName(), $this->reason($reason), $this->now());
        $this->journal->record($actor, 'payment.cancelled', sprintf('Versement annulé (%s) : %s du %s — motif : %s', $payment->getContact()->getName(), GestionJournal::fcfa($payment->getAmount()), $payment->getPaidOn()->format('d/m/Y'), $payment->getCancelReason()), $payment->getContact()->getId(), $payment->getAmount());
        $this->em->flush();

        return $payment;
    }

    // ── Contrôles communs ───────────────────────────────────────────────────

    /** @param array<string, string> $errors */
    private function amount(mixed $raw, string $field, array &$errors, string $message = 'Indiquez un montant (en FCFA).'): ?int
    {
        if (\is_int($raw) && $raw >= 1 && $raw <= self::MAX_AMOUNT) {
            return $raw;
        }
        $errors[$field] = $message;

        return null;
    }

    /** @param array<string, string> $errors */
    private function day(mixed $raw, string $field, array &$errors, string $message, bool $allowFuture = false): ?\DateTimeImmutable
    {
        if (!\is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            $errors[$field] = $message;

            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $raw) {
            $errors[$field] = $message;

            return null;
        }
        $today = $this->today();
        if (!$allowFuture && $raw > $today) {
            $errors[$field] = 'Ce jour n’est pas encore arrivé.';

            return null;
        }
        $oldest = (new \DateTimeImmutable($today))->modify(sprintf('-%d years', self::MAX_YEARS_BACK))->format('Y-m-d');
        $latest = (new \DateTimeImmutable($today))->modify(sprintf('+%d years', self::MAX_YEARS_BACK))->format('Y-m-d');
        if ($raw < $oldest || $raw > $latest) {
            $errors[$field] = 'Date trop éloignée.';

            return null;
        }

        return $day;
    }

    private function reason(mixed $raw): string
    {
        $reason = TextInput::clean($raw);
        if ($reason === null || TextInput::length($reason) < 3 || TextInput::length($reason) > 200) {
            throw ApiException::validation(['reason' => 'Indiquez le motif de l’annulation (3 à 200 caractères).'], 'Indiquez le motif de l’annulation (3 à 200 caractères).');
        }

        return $reason;
    }

    public static function methodLabel(string $method): string
    {
        return self::METHOD_LABELS[$method] ?? $method;
    }

    public static function dayString(\DateTimeImmutable $day): string
    {
        return $day->format('Y-m-d');
    }

    public static function at(?\DateTimeImmutable $at): ?string
    {
        return $at !== null ? ApiDate::format($at) : null;
    }
}
