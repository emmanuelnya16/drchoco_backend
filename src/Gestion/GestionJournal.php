<?php

namespace App\Gestion;

use App\Entity\Admin;
use App\Entity\GestionEvent;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Historique de l'application Gestion (21/12/2026), affiché au gérant et au propriétaire : chaque action importante y
 * laisse une phrase claire. Enregistré avec l'action elle-même (même `flush`).
 */
final class GestionJournal
{
    private const NNBSP = "\u{202F}";

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
    ) {}

    /** `$actorName` : auteur hors de l'équipe (fournisseur ou partenaire depuis son espace, 01/01/2027). */
    public function record(?Admin $actor, string $action, string $label, ?int $contactId = null, ?int $amount = null, ?string $actorName = null): void
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $this->em->persist(new GestionEvent($now, $actor, $actor?->getName() ?? $actorName ?? 'Système', $action, $label, $contactId, $amount));
    }

    /** « 200 000 FCFA » */
    public static function fcfa(int $amount): string
    {
        return number_format($amount, 0, ',', self::NNBSP) . self::NNBSP . 'FCFA';
    }
}
