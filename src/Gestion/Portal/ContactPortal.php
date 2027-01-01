<?php

namespace App\Gestion\Portal;

use App\Account\PhoneNumber;
use App\Api\ApiException;
use App\Entity\Admin;
use App\Entity\GestionContact;
use App\Entity\GestionDebt;
use App\Entity\GestionPayment;
use App\Entity\User;
use App\Gestion\ContactBook;
use App\Gestion\GestionJournal;
use App\Media\PrivateMediaStorage;
use App\Repository\GestionContactRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Espace fournisseurs et partenaires (01/01/2027).
 *
 * Côté caisse :
 *  - la caissière donne l'accès depuis la fiche (un mobile du Cameroun : le fournisseur s'y connecte avec un code
 *    WhatsApp, comme les clients), ou le retire ;
 *  - elle joint la photo de la preuve d'un versement ;
 *  - elle confirme (« Reçu ») ou refuse (« Pas reçu », avec une note) un versement envoyé par un partenaire ;
 *  - après une contestation, elle redemande la confirmation (ou annule l'élément, avec son motif).
 * Côté fournisseur ou partenaire (compte client du même numéro) :
 *  - il voit ses fiches, confirme ou conteste les marchandises et les versements de DR Choco ;
 *  - une boutique partenaire envoie ses versements, avec la photo de la preuve.
 * Tout est noté dans l'historique de la Gestion, et l'autre partie est prévenue (PortalNotifier).
 */
final class ContactPortal
{
    public const SHOP_NAME = 'DR Choco L’Incompris';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ContactBook $book,
        private readonly GestionJournal $journal,
        private readonly PortalNotifier $notifier,
        private readonly ReceiptNumbers $receipts,
        private readonly PrivateMediaStorage $storage,
        private readonly GestionContactRepository $contacts,
    ) {}

    // ── Côté caisse ─────────────────────────────────────────────────────────

    /** @param array<string, mixed> $body `{ phone? }` (par défaut, le téléphone de la fiche) */
    public function openAccess(Admin $actor, GestionContact $contact, array $body): void
    {
        if (!$contact->isActive()) {
            throw new ApiException(409, 'CONTACT_ARCHIVED', 'Cette fiche est archivée : réactivez-la avant de donner un accès.');
        }
        $raw = \array_key_exists('phone', $body) ? $body['phone'] : $contact->getPhone();
        $phone = PhoneNumber::normalizeCameroonMobile($raw);
        if ($phone === null) {
            $message = 'Indiquez un mobile du Cameroun (9 chiffres, ex. 6 90 00 00 00) : le code de connexion arrive sur WhatsApp.';

            throw ApiException::validation(['phone' => $message], $message);
        }
        $changed = $contact->getPortalPhone() !== null && $contact->getPortalPhone() !== $phone;
        $contact->openPortal($phone, $actor->getName(), $this->book->now());
        $this->journal->record($actor, 'contact.portal_opened', sprintf(
            '%s pour %s (%s)',
            $changed ? 'Numéro de l’espace en ligne changé' : 'Espace en ligne ouvert',
            $contact->getName(),
            PhoneNumber::mask($phone),
        ), $contact->getId());
        $this->em->flush();
    }

    public function closeAccess(Admin $actor, GestionContact $contact): void
    {
        if (!$contact->hasPortal()) {
            throw new ApiException(409, 'NO_PORTAL', 'Cette fiche n’a pas d’espace en ligne.');
        }
        $contact->closePortal();
        $this->journal->record($actor, 'contact.portal_closed', sprintf('Espace en ligne fermé pour %s', $contact->getName()), $contact->getId());
        $this->em->flush();
    }

    /** Photo de la preuve d'un versement enregistré à la caisse (remplace la précédente). */
    public function attachProof(Admin $actor, GestionPayment $payment, Request $request): void
    {
        if ($payment->isCancelled()) {
            throw new ApiException(409, 'ALREADY_CANCELLED', 'Ce versement est annulé.');
        }
        if ($payment->isDeclaredByContact()) {
            throw new ApiException(409, 'DECLARED_BY_CONTACT', 'La preuve de ce versement a été envoyée par le partenaire.');
        }
        $image = ProofImage::read($request, true);
        $previous = $payment->getProofPath();
        $path = $this->storage->store('gestion-proofs/' . $payment->getContact()->getId(), $image['extension'], $image['bytes']);
        $payment->setProof($path, $image['mime']);
        $this->journal->record($actor, 'payment.proof_added', sprintf('Preuve jointe au versement de %s (%s)', GestionJournal::fcfa($payment->getAmount()), $payment->getContact()->getName()), $payment->getContact()->getId(), $payment->getAmount());
        try {
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->storage->delete($path);
            throw $e;
        }
        if ($previous !== null) {
            $this->storage->delete($previous);
        }
    }

    /** « Reçu » ou « Pas reçu » sur un versement envoyé par un partenaire depuis son espace. */
    public function review(Admin $actor, GestionPayment $payment, bool $received, mixed $note): void
    {
        $contact = $payment->getContact();
        if (!$payment->isDeclaredByContact()) {
            throw new ApiException(409, 'NOT_DECLARED', 'Ce versement a été enregistré à la caisse : il n’y a rien à vérifier.');
        }
        $this->assertOpen($payment->isCancelled(), $payment->isAwaitingConfirmation());
        $now = $this->book->now();
        if ($received) {
            $payment->confirmBy($actor->getName(), $now);
            $this->em->flush();
            $this->receipts->issue($payment, $now);
            $this->journal->record($actor, 'payment.confirmed', sprintf('Versement de %s reçu de %s, confirmé par la caisse (reçu %s)', GestionJournal::fcfa($payment->getAmount()), $contact->getName(), $payment->getReceiptLabel()), $contact->getId(), $payment->getAmount());
            $this->em->flush();
            $this->notifier->toContact($contact, 'Versement reçu par DR Choco', sprintf('%s du %s : reçu %s. Il est déduit de ce que vous devez.', GestionJournal::fcfa($payment->getAmount()), $payment->getPaidOn()->format('d/m/Y'), $payment->getReceiptLabel()));

            return;
        }
        $reason = ContactBook::disputeNote($note, 'Expliquez au partenaire pourquoi (3 à 300 caractères).');
        $payment->disputeBy($actor->getName(), $reason, $now);
        $this->journal->record($actor, 'payment.rejected', sprintf('Versement de %s envoyé par %s non reconnu par la caisse : %s', GestionJournal::fcfa($payment->getAmount()), $contact->getName(), $reason), $contact->getId(), $payment->getAmount());
        $this->em->flush();
        $this->notifier->toContact($contact, 'Versement non reconnu par DR Choco', sprintf('%s du %s : %s', GestionJournal::fcfa($payment->getAmount()), $payment->getPaidOn()->format('d/m/Y'), $reason));
    }

    /** Après une contestation (ou pour un élément enregistré avant l'ouverture de l'espace) : redemander la confirmation. */
    public function resend(Admin $actor, GestionDebt|GestionPayment $item): void
    {
        $contact = $item->getContact();
        if (!$contact->hasPortal()) {
            throw new ApiException(409, 'NO_PORTAL', 'Donnez d’abord un accès à l’espace en ligne.');
        }
        if ($item->isCancelled()) {
            throw new ApiException(409, 'ALREADY_CANCELLED', 'Cet élément est annulé.');
        }
        if ($item instanceof GestionPayment && (!$contact->isSupplier() || $item->isDeclaredByContact())) {
            throw new ApiException(409, 'NOTHING_TO_CONFIRM', 'Ce versement n’a pas à être confirmé par le partenaire.');
        }
        if (\in_array($item->getConfirmation(), [Confirmation::PENDING, Confirmation::CONFIRMED], true)) {
            throw new ApiException(409, $item->isAwaitingConfirmation() ? 'ALREADY_PENDING' : 'ALREADY_CONFIRMED', $item->isAwaitingConfirmation() ? 'La confirmation est déjà demandée.' : 'C’est déjà confirmé.');
        }
        $item->requestConfirmation($this->book->now());
        if ($item instanceof GestionDebt) {
            $this->journal->record($actor, 'debt.resent', sprintf('Confirmation redemandée à %s : marchandise %s (%s)', $contact->getName(), $item->getLabel(), GestionJournal::fcfa($item->getAmount())), $contact->getId(), $item->getAmount());
            $body = sprintf('Marchandise « %s », %s : merci de la vérifier et de la confirmer.', $item->getLabel(), GestionJournal::fcfa($item->getAmount()));
        } else {
            $this->journal->record($actor, 'payment.resent', sprintf('Confirmation redemandée à %s : versement de %s du %s', $contact->getName(), GestionJournal::fcfa($item->getAmount()), $item->getPaidOn()->format('d/m/Y')), $contact->getId(), $item->getAmount());
            $body = sprintf('Versement de %s du %s : merci de confirmer si vous l’avez reçu.', GestionJournal::fcfa($item->getAmount()), $item->getPaidOn()->format('d/m/Y'));
        }
        $this->em->flush();
        $this->notifier->toContact($contact, 'DR Choco vous redemande une confirmation', $body);
    }

    // ── Côté fournisseur ou partenaire ──────────────────────────────────────

    /** @return list<GestionContact> fiches ouvertes au numéro de ce compte */
    public function contactsOf(User $user): array
    {
        return $this->contacts->findBy(['portalPhone' => $user->getPhone()], ['isActive' => 'DESC', 'name' => 'ASC', 'id' => 'ASC']);
    }

    public function contactOf(User $user, string $id): GestionContact
    {
        $contact = ctype_digit($id) && \strlen($id) <= 10 ? $this->contacts->find((int) $id) : null;
        if (!$contact instanceof GestionContact || !$this->owns($user, $contact)) {
            throw ApiException::notFound('CONTACT_NOT_FOUND', 'Cet espace est introuvable.');
        }

        return $contact;
    }

    public function owns(User $user, GestionContact $contact): bool
    {
        return $contact->getPortalPhone() !== null && $contact->getPortalPhone() === $user->getPhone();
    }

    /** « C'est exact » ou « Ce n'est pas exact » sur une marchandise. */
    public function answerDebt(User $user, GestionDebt $debt, bool $agrees, mixed $note): void
    {
        $contact = $debt->getContact();
        $this->assertOwner($user, $contact);
        $this->assertOpen($debt->isCancelled(), $debt->isAwaitingConfirmation());
        $now = $this->book->now();
        $what = sprintf('la marchandise %s (%s)', $debt->getLabel(), GestionJournal::fcfa($debt->getAmount()));
        if ($agrees) {
            $debt->confirmBy($contact->getName(), $now);
            $this->journal->record(null, 'debt.confirmed', sprintf('%s confirme %s', $contact->getName(), $what), $contact->getId(), $debt->getAmount(), $contact->getName());
            $this->em->flush();
            $this->notifier->toCashiers($contact, sprintf('%s a confirmé', $contact->getName()), sprintf('Marchandise « %s », %s : montant et échéances confirmés.', $debt->getLabel(), GestionJournal::fcfa($debt->getAmount())));

            return;
        }
        $reason = ContactBook::disputeNote($note);
        $debt->disputeBy($contact->getName(), $reason, $now);
        $this->journal->record(null, 'debt.disputed', sprintf('%s conteste %s : %s', $contact->getName(), $what, $reason), $contact->getId(), $debt->getAmount(), $contact->getName());
        $this->em->flush();
        $body = sprintf('Marchandise « %s », %s : %s', $debt->getLabel(), GestionJournal::fcfa($debt->getAmount()), $reason);
        $this->notifier->toCashiers($contact, sprintf('%s conteste une marchandise', $contact->getName()), $body);
        $this->notifier->toManagers($contact, sprintf('Marchandise contestée par %s', $contact->getName()), $body);
    }

    /** « J'ai reçu » (le reçu de versement est créé) ou « Je n'ai pas reçu » sur un versement de DR Choco. */
    public function answerPayment(User $user, GestionPayment $payment, bool $received, mixed $note): void
    {
        $contact = $payment->getContact();
        $this->assertOwner($user, $contact);
        if ($payment->isDeclaredByContact()) {
            throw new ApiException(409, 'NOTHING_TO_CONFIRM', 'C’est votre propre versement : DR Choco le vérifie.');
        }
        $this->assertOpen($payment->isCancelled(), $payment->isAwaitingConfirmation());
        $now = $this->book->now();
        $what = sprintf('%s du %s', GestionJournal::fcfa($payment->getAmount()), $payment->getPaidOn()->format('d/m/Y'));
        if ($received) {
            $payment->confirmBy($contact->getName(), $now);
            $this->em->flush();
            $this->receipts->issue($payment, $now);
            $this->journal->record(null, 'payment.confirmed', sprintf('%s confirme avoir reçu le versement de %s (reçu %s)', $contact->getName(), $what, $payment->getReceiptLabel()), $contact->getId(), $payment->getAmount(), $contact->getName());
            $this->em->flush();
            $this->notifier->toCashiers($contact, sprintf('%s a reçu le versement', $contact->getName()), sprintf('Versement de %s confirmé : reçu %s.', $what, $payment->getReceiptLabel()));

            return;
        }
        $reason = ContactBook::disputeNote($note);
        $payment->disputeBy($contact->getName(), $reason, $now);
        $this->journal->record(null, 'payment.disputed', sprintf('%s dit ne pas avoir reçu le versement de %s : %s', $contact->getName(), $what, $reason), $contact->getId(), $payment->getAmount(), $contact->getName());
        $this->em->flush();
        $body = sprintf('Versement de %s : %s', $what, $reason);
        $this->notifier->toCashiers($contact, sprintf('%s conteste un versement', $contact->getName()), $body);
        $this->notifier->toManagers($contact, sprintf('Versement contesté par %s', $contact->getName()), $body);
    }

    /** Une boutique partenaire envoie un versement, avec la photo de la preuve : il compte une fois confirmé par la caisse. */
    public function declarePayment(User $user, GestionContact $contact, Request $request): GestionPayment
    {
        $this->assertOwner($user, $contact);
        if ($contact->isSupplier()) {
            throw ApiException::forbidden('Ce sont les versements de DR Choco qui s’affichent ici : confirmez-les ci-dessous.');
        }
        if (!$contact->isActive()) {
            throw new ApiException(409, 'CONTACT_ARCHIVED', 'Cet espace est fermé. Contactez DR Choco.');
        }
        $raw = $request->request->all();
        $amount = $raw['amount'] ?? null;
        $fields = $this->book->paymentFields([
            'amount'  => \is_string($amount) && ctype_digit($amount) && \strlen($amount) <= 10 ? (int) $amount : $amount,
            'paidOn'  => $raw['paidOn'] ?? null,
            'method'  => $raw['method'] ?? null,
            'note'    => isset($raw['note']) && \is_string($raw['note']) && trim($raw['note']) !== '' ? $raw['note'] : null,
        ]);
        $image = ProofImage::read($request, true);
        $path = $this->storage->store('gestion-proofs/' . $contact->getId(), $image['extension'], $image['bytes']);
        $payment = new GestionPayment($contact, $fields['amount'], $fields['paidOn'], $fields['method'], $fields['note'], $this->book->now(), $contact->getName());
        $payment->markDeclaredByContact();
        $payment->setProof($path, $image['mime']);
        $payment->requestConfirmation($this->book->now());
        $this->em->persist($payment);
        $this->journal->record(null, 'payment.declared', sprintf('%s a envoyé un versement de %s (%s, le %s), à vérifier', $contact->getName(), GestionJournal::fcfa($fields['amount']), ContactBook::methodLabel($fields['method']), $fields['paidOn']->format('d/m/Y')), $contact->getId(), $fields['amount'], $contact->getName());
        try {
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->storage->delete($path);
            throw $e;
        }
        $this->notifier->toCashiers($contact, sprintf('%s a envoyé un versement', $contact->getName()), sprintf('%s par %s le %s : vérifiez la preuve et confirmez.', GestionJournal::fcfa($fields['amount']), ContactBook::methodLabel($fields['method']), $fields['paidOn']->format('d/m/Y')));

        return $payment;
    }

    // ── Contrôles ───────────────────────────────────────────────────────────

    private function assertOwner(User $user, GestionContact $contact): void
    {
        if (!$this->owns($user, $contact)) {
            throw ApiException::notFound('NOT_FOUND', 'Élément introuvable.');
        }
    }

    private function assertOpen(bool $cancelled, bool $awaiting): void
    {
        if ($cancelled) {
            throw new ApiException(409, 'ALREADY_CANCELLED', 'Cet élément a été annulé.');
        }
        if (!$awaiting) {
            throw new ApiException(409, 'ALREADY_ANSWERED', 'Une réponse a déjà été donnée.');
        }
    }
}
