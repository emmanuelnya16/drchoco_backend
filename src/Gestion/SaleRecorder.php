<?php

namespace App\Gestion;

use App\Account\PhoneNumber;
use App\Account\TextInput;
use App\Api\ApiDate;
use App\Api\ApiException;
use App\Audit\AuditLog;
use App\Entity\Admin;
use App\Entity\GestionSale;
use App\Entity\GestionSaleLine;
use App\Repository\GestionSaleRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;

/**
 * Caisse de la boutique (application Gestion, 21/12/2026) : enregistrement et annulation des ventes.
 *
 * Enregistrement (caissière seulement, dans la boutique de sa ville) :
 *  - identifiant choisi par l'appareil (UUID) : renvoyer la même vente (coupure pendant l'envoi, file hors connexion)
 *    rend la vente déjà enregistrée, sans la compter deux fois ; le même identifiant venu d'un autre compte : 409 ;
 *  - heure : celle de l'appareil au moment de la vente, corrigée de l'avance ou du retard de son horloge (mesuré à
 *    l'envoi grâce à `sentAt`), au-delà de 2 minutes d'écart ; jamais dans le futur ;
 *  - 1 à 50 lignes : nom de l'article (1 à 120 caractères), quantité (1 à 999), prix unitaire (1 à 10 000 000 FCFA) ;
 *  - mode de paiement : espèces, Orange Money ou MTN MoMo ;
 *  - une vente annulée sur l'appareil avant son envoi arrive avec `cancelled` { at, reason } : elle est gardée,
 *    annulée, avec son motif (rien ne disparaît sans trace) ;
 *  - caissière du jour (`operatorName`, 2 à 60 caractères) : la personne qui tient la caisse sur ce compte ; facultative
 *    pour les ventes envoyées par une application pas encore mise à jour ;
 *  - téléphone du client (`customerPhone`), facultatif : numéro mobile camerounais, gardé au format +237… ;
 *  - numéro de vente (« V-000123 ») donné à l'arrivée, à la suite du dernier.
 *
 * Annulation : la caissière, pour ses propres ventes, à tout moment ; motif (3 à 200 caractères) facultatif dans les
 * 15 minutes qui suivent la vente, obligatoire ensuite. L'administration consulte seulement : elle n'annule pas.
 * Une vente n'est jamais effacée ; chaque annulation est notée dans l'historique.
 */
final class SaleRecorder
{
    /** Minutes après la vente pendant lesquelles une annulation se fait sans motif. */
    public const CANCEL_WINDOW_MINUTES = 15;
    public const MAX_LINES = 50;
    public const MAX_QUANTITY = 999;
    public const MAX_UNIT_PRICE = 10_000_000;
    private const MAX_TOTAL = 2_000_000_000;
    /** Écart d'horloge en dessous duquel l'heure de l'appareil est gardée telle quelle. */
    private const SKEW_TOLERANCE_SECONDS = 120;
    /** Une vente plus ancienne vient forcément d'une horloge fausse ou d'une erreur. */
    private const MAX_AGE_DAYS = 400;
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    public function __construct(
        private readonly GestionSaleRepository $sales,
        private readonly EntityManagerInterface $em,
        private readonly ManagerRegistry $registry,
        private readonly ClockInterface $clock,
        private readonly AuditLog $audit,
        private readonly GestionJournal $journal,
    ) {}

    public function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{sale: GestionSale, created: bool}
     */
    public function record(Admin $cashier, array $body): array
    {
        if (!$cashier->isCashier() || $cashier->getCity() === null) {
            throw ApiException::forbidden('La caisse est réservée aux caissières.');
        }
        $id = \is_string($body['id'] ?? null) ? strtolower(trim($body['id'])) : '';
        if (preg_match(self::UUID, $id) !== 1) {
            throw ApiException::validation(['id' => 'Identifiant de vente invalide.'], 'Identifiant de vente invalide.');
        }

        $existing = $this->sales->find($id);
        if ($existing !== null) {
            return ['sale' => $this->again($existing, $cashier, $body), 'created' => false];
        }

        $now = $this->now();
        $errors = [];
        [$soldAt, $deviceSoldAt, $skew] = $this->timing($body, $now, $errors);
        $payment = $body['paymentMethod'] ?? null;
        if (!\in_array($payment, GestionSale::PAYMENTS, true)) {
            $errors['paymentMethod'] = 'Choisissez le mode de paiement : espèces, Orange Money ou MTN MoMo.';
        }
        $lines = $this->lines($body['lines'] ?? null, $errors);
        $operator = $this->operatorName($body['operatorName'] ?? null, $errors);
        $customerPhone = $this->customerPhone($body['customerPhone'] ?? null, $errors);
        $cancelled = \array_key_exists('cancelled', $body) && $body['cancelled'] !== null
            ? $this->offlineCancellation($body['cancelled'], $deviceSoldAt, $errors)
            : null;
        if ($errors !== []) {
            throw ApiException::validation($errors, reset($errors));
        }

        $sale = (new GestionSale($id, $cashier, (string) $cashier->getCity(), $now))
            ->setTiming($soldAt, $deviceSoldAt, $skew)
            ->setPaymentMethod((string) $payment)
            ->setOperatorName($operator)
            ->setCustomerPhone($customerPhone);
        foreach ($lines as $position => [$label, $quantity, $unitPrice]) {
            $sale->addLine(new GestionSaleLine($sale, $position, $label, ArticleLabel::key($label), $quantity, $unitPrice));
        }
        if ($cancelled !== null) {
            $sale->cancel($cashier, $cancelled['reason'], $now);
        }

        try {
            $this->em->persist($sale);
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            // Même vente envoyée deux fois au même moment (deux onglets, double envoi) : la première l'emporte.
            $this->registry->resetManager();
            $winner = $this->registry->getManager()->find(GestionSale::class, $id);
            if (!$winner instanceof GestionSale) {
                throw new ApiException(409, 'SALE_ID_TAKEN', 'Cette vente n’a pas pu être enregistrée. Réessayez.');
            }

            return ['sale' => $this->again($winner, $cashier, $body), 'created' => false];
        }
        $this->assignNumber($sale);
        if ($cancelled !== null) {
            $this->audit->record('gestion.sale_cancelled', $cashier, ['sale' => $id, 'total' => $sale->getTotal(), 'offline' => true]);
            $this->journalCancel($cashier, $sale);
            $this->em->flush();
        }

        return ['sale' => $sale, 'created' => true];
    }

    public function canCancel(Admin $actor, GestionSale $sale, ?\DateTimeImmutable $now = null): bool
    {
        if ($sale->isCancelled()) {
            return false;
        }

        return $actor->isCashier() && $sale->getCashier()?->getId() === $actor->getId();
    }

    /** Heure à partir de laquelle un motif est obligatoire pour annuler cette vente. */
    public static function reasonRequiredFrom(GestionSale $sale): \DateTimeImmutable
    {
        return $sale->getSoldAt()->modify(sprintf('+%d minutes', self::CANCEL_WINDOW_MINUTES));
    }

    public function cancel(Admin $actor, GestionSale $sale, mixed $rawReason): GestionSale
    {
        if ($sale->isCancelled()) {
            throw new ApiException(409, 'SALE_ALREADY_CANCELLED', 'Cette vente est déjà annulée.');
        }
        if (!$this->canCancel($actor, $sale)) {
            throw ApiException::forbidden('C’est la caissière qui annule ses ventes : l’administration consulte seulement.');
        }
        $now = $this->now();
        $required = $now > self::reasonRequiredFrom($sale);
        $reason = $this->optionalReason($rawReason, $required);
        if ($reason === false) {
            $message = $required
                ? sprintf('Après %d minutes, indiquez le motif de l’annulation (3 à 200 caractères).', self::CANCEL_WINDOW_MINUTES)
                : 'Le motif doit faire 3 à 200 caractères.';
            throw ApiException::validation(['reason' => $message], $message);
        }
        $sale->cancel($actor, $reason, $now);
        $this->journalCancel($actor, $sale);
        $this->em->flush();
        $this->audit->record('gestion.sale_cancelled', $actor, ['sale' => $sale->getId(), 'total' => $sale->getTotal()]);

        return $sale;
    }

    // ── Interne ───────────────────────────────────────────────────────────

    /** Historique de la Gestion : « Vente V-000123 de 15 000 FCFA annulée (14:05, Awa, Yaoundé) — motif : … ». */
    private function journalCancel(Admin $actor, GestionSale $sale): void
    {
        $time = $sale->getSoldAt()->setTimezone(new \DateTimeZone(GestionPeriod::TIMEZONE))->format('d/m H:i');
        $reason = $sale->getCancelReason();
        $number = $sale->getNumberLabel();
        $this->journal->record($actor, 'sale.cancelled', sprintf('Vente %sde %s annulée (%s, %s, %s)', $number !== null ? $number . ' ' : '', GestionJournal::fcfa($sale->getTotal()), $time, $sale->getSellerName(), $sale->getShopCity()) . ($reason !== null ? ' — motif : ' . $reason : ' — sans motif, dans les ' . self::CANCEL_WINDOW_MINUTES . ' minutes'), null, $sale->getTotal());
    }

    /**
     * Numéro de vente : le suivant du plus grand déjà donné, écrit en une seule requête juste après l'enregistrement.
     * Deux ventes arrivées au même instant : l'index unique refuse la seconde, qui reprend le numéro suivant.
     */
    private function assignNumber(GestionSale $sale): void
    {
        $db = $this->em->getConnection();
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            try {
                $db->executeStatement(
                    'UPDATE gestion_sales SET number = (SELECT next_number FROM (SELECT COALESCE(MAX(number), 0) + 1 AS next_number FROM gestion_sales) AS t) WHERE id = ? AND number IS NULL',
                    [$sale->getId()],
                );
                break;
            } catch (UniqueConstraintViolationException) {
                usleep(10_000 * $attempt);
            }
        }
        $number = $db->fetchOne('SELECT number FROM gestion_sales WHERE id = ?', [$sale->getId()]);
        if ($number !== false && $number !== null) {
            $sale->setNumber((int) $number);
            // Déjà écrit en base : Doctrine ne doit pas le réécrire
            $this->em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($sale), 'number', (int) $number);
        }
    }

    /**
     * Caissière du jour : 2 à 60 caractères ; absente (application pas encore mise à jour) : null.
     *
     * @param array<string, string> $errors
     */
    private function operatorName(mixed $raw, array &$errors): ?string
    {
        $name = TextInput::clean($raw);
        if ($name === null || $name === '') {
            return null;
        }
        if (TextInput::length($name) < 2 || TextInput::length($name) > GestionSale::OPERATOR_MAX_LENGTH) {
            $errors['operatorName'] = sprintf('Caissière du jour : 2 à %d caractères.', GestionSale::OPERATOR_MAX_LENGTH);

            return null;
        }

        return $name;
    }

    /**
     * Téléphone du client, facultatif : numéro mobile camerounais, gardé au format +237….
     *
     * @param array<string, string> $errors
     */
    private function customerPhone(mixed $raw, array &$errors): ?string
    {
        if ($raw === null || (\is_string($raw) && trim($raw) === '')) {
            return null;
        }
        $phone = PhoneNumber::normalizeCameroonMobile($raw);
        if ($phone === null) {
            $errors['customerPhone'] = 'Téléphone du client invalide : un numéro mobile du Cameroun (9 chiffres, ex. 6 90 00 00 00).';
        }

        return $phone;
    }

    /**
     * Vente déjà enregistrée sous cet identifiant : rendue telle quelle à son auteur. Une annulation faite sur l'appareil
     * avant que la réponse du premier envoi n'arrive est appliquée maintenant, aux mêmes conditions.
     *
     * @param array<string, mixed> $body
     */
    private function again(GestionSale $sale, Admin $cashier, array $body): GestionSale
    {
        if ($sale->getCashier()?->getId() !== $cashier->getId()) {
            throw new ApiException(409, 'SALE_ID_TAKEN', 'Cette vente appartient à un autre compte.');
        }
        $offline = $body['cancelled'] ?? null;
        if (\is_array($offline) && !$sale->isCancelled()) {
            $errors = [];
            $cancelled = $this->offlineCancellation($offline, $sale->getDeviceSoldAt(), $errors);
            if ($cancelled !== null) {
                $sale->cancel($cashier, $cancelled['reason'], $this->now());
                $this->journalCancel($cashier, $sale);
                $this->em->flush();
                $this->audit->record('gestion.sale_cancelled', $cashier, ['sale' => $sale->getId(), 'total' => $sale->getTotal(), 'offline' => true]);
            }
        }

        return $sale;
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $errors
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: int}
     */
    private function timing(array $body, \DateTimeImmutable $now, array &$errors): array
    {
        $deviceSoldAt = self::date($body['soldAt'] ?? null);
        if ($deviceSoldAt === null) {
            $errors['soldAt'] = 'Heure de la vente invalide.';

            return [$now, $now, 0];
        }
        $sentAt = self::date($body['sentAt'] ?? null);
        $skew = $sentAt !== null ? $sentAt->getTimestamp() - $now->getTimestamp() : 0;
        $soldAt = abs($skew) > self::SKEW_TOLERANCE_SECONDS ? $deviceSoldAt->modify(sprintf('%+d seconds', -$skew)) : $deviceSoldAt;
        if ($soldAt > $now) {
            $soldAt = $now;
        }
        if ($soldAt < $now->modify(sprintf('-%d days', self::MAX_AGE_DAYS))) {
            $errors['soldAt'] = 'Heure de la vente invalide : vérifiez la date et l’heure de l’appareil.';
        }

        return [$soldAt, $deviceSoldAt, $skew];
    }

    /**
     * @param array<string, string> $errors
     *
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private function lines(mixed $raw, array &$errors): array
    {
        if (!\is_array($raw) || !array_is_list($raw) || $raw === []) {
            $errors['lines'] = 'Ajoutez au moins un article.';

            return [];
        }
        if (\count($raw) > self::MAX_LINES) {
            $errors['lines'] = sprintf('Une vente compte au plus %d articles.', self::MAX_LINES);

            return [];
        }
        $lines = [];
        $total = 0;
        foreach ($raw as $index => $line) {
            $n = $index + 1;
            $label = \is_array($line) ? TextInput::clean($line['label'] ?? null) : null;
            $quantity = \is_array($line) ? ($line['quantity'] ?? null) : null;
            $unitPrice = \is_array($line) ? ($line['unitPrice'] ?? null) : null;
            if ($label === null || $label === '') {
                $errors["lines.$index.label"] = "Article $n : écrivez son nom.";
            } elseif (TextInput::length($label) > 120) {
                $errors["lines.$index.label"] = "Article $n : 120 caractères au plus.";
            }
            if (!\is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY) {
                $errors["lines.$index.quantity"] = "Article $n : quantité entre 1 et " . self::MAX_QUANTITY . '.';
            }
            if (!\is_int($unitPrice) || $unitPrice < 1 || $unitPrice > self::MAX_UNIT_PRICE) {
                $errors["lines.$index.unitPrice"] = "Article $n : indiquez le prix (1 à 10 000 000 FCFA).";
            }
            if (\is_int($quantity) && \is_int($unitPrice)) {
                $total += $quantity * $unitPrice;
            }
            $lines[] = [(string) $label, (int) $quantity, (int) $unitPrice];
        }
        if ($total > self::MAX_TOTAL) {
            $errors['lines'] = 'Montant total trop élevé.';
        }

        return $lines;
    }

    /**
     * @param array<string, string> $errors
     *
     * @return array{reason: ?string}|null
     */
    private function offlineCancellation(mixed $raw, \DateTimeImmutable $deviceSoldAt, array &$errors): ?array
    {
        $at = \is_array($raw) ? self::date($raw['at'] ?? null) : null;
        if ($at === null || $at < $deviceSoldAt->modify('-1 minute')) {
            $errors['cancelled'] = 'Annulation invalide : heure d’annulation manquante ou avant la vente.';

            return null;
        }
        // Délai du motif compté avec l'horloge de l'appareil (vente et annulation faites hors connexion), une minute de marge
        $reason = $this->optionalReason($raw['reason'] ?? null, $at > $deviceSoldAt->modify(sprintf('+%d minutes', self::CANCEL_WINDOW_MINUTES + 1)));
        if ($reason === false) {
            $errors['cancelled'] = sprintf('Annulation invalide : après %d minutes, motif de 3 à 200 caractères.', self::CANCEL_WINDOW_MINUTES);

            return null;
        }

        return ['reason' => $reason];
    }

    /**
     * Motif d'une annulation : null s'il est absent et pas obligatoire ; false s'il manque (obligatoire) ou s'il est
     * donné mais invalide (moins de 3 ou plus de 200 caractères).
     */
    private function optionalReason(mixed $raw, bool $required): string|false|null
    {
        $clean = TextInput::clean($raw);
        if ($clean === null || $clean === '') {
            return $required ? false : null;
        }

        return $this->reason($raw) ?? false;
    }

    private function reason(mixed $raw): ?string
    {
        $reason = TextInput::clean($raw);
        if ($reason === null || TextInput::length($reason) < 3 || TextInput::length($reason) > 200) {
            return null;
        }

        return $reason;
    }

    private static function date(mixed $raw): ?\DateTimeImmutable
    {
        if (!\is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/D', $raw) !== 1) {
            return null;
        }
        try {
            return ApiDate::parse($raw);
        } catch (\Exception) {
            return null;
        }
    }
}
