<?php

namespace App\Controller\Gestion;

use App\Api\ApiException;
use App\Api\ApiJson;
use App\Catalog\ShopCity;
use App\Entity\Admin;
use App\Entity\GestionEvent;
use App\Gestion\ContactBook;
use App\Gestion\GestionPeriod;
use App\Gestion\GestionReport;
use App\Repository\GestionContactRepository;
use App\Repository\GestionEventRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Rapports et historique de l'application Gestion (21/12/2026), consultés par le gérant et le propriétaire dans
 * l'administration (« Gestion de la boutique »).
 */
final class GestionReportController
{
    /** Familles de l'historique : ventes annulées, fournisseurs et partenaires, comptes des caissières. */
    private const EVENT_TYPES = [
        'sales'    => ['sale.'],
        'contacts' => ['contact.', 'debt.', 'payment.', 'dues.'],
        'team'     => ['cashier.'],
    ];
    private const EVENTS_PAGE = 30;

    public function __construct(
        private readonly GestionReport $report,
        private readonly ContactBook $book,
        private readonly GestionEventRepository $events,
        private readonly GestionContactRepository $contacts,
    ) {}

    /**
     * GET /api/gestion/reports?period=day|week|month|quarter|year&date=AAAA-MM-JJ&city=Yaoundé|Douala
     * → `{ period, previous, next, today, city, sales, previousSales, online, previousOnline, contacts }`. Sans date : la période en cours.
     */
    #[Route('/gestion/reports', name: 'api_gestion_reports', methods: ['GET'])]
    public function report(Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertManager($admin);
        $kind = self::query($request, 'period') ?? 'day';
        if (!\in_array($kind, GestionPeriod::KINDS, true)) {
            throw ApiException::validation(['period' => 'Période invalide : jour, semaine, mois, trimestre ou année.'], 'Période invalide.');
        }
        $period = GestionPeriod::of($kind, GestionPeriod::localDate(self::query($request, 'date'), $this->book->now()));
        $city = null;
        $rawCity = self::query($request, 'city');
        if ($rawCity !== null && $rawCity !== '') {
            $city = ShopCity::normalize($rawCity) ?? throw ApiException::validation(['city' => 'Choisissez Yaoundé ou Douala.'], 'Choisissez Yaoundé ou Douala.');
        }

        return ApiJson::noStore($this->report->build($period, $city));
    }

    /**
     * GET /api/gestion/events?type=sales|contacts|team&before=<id>&limit=30&contactId=<id>
     * → `{ events: [{ id, at, actor, action, label, contactId, amount }], nextBefore }` (`nextBefore` : null à la fin).
     */
    #[Route('/gestion/events', name: 'api_gestion_events', methods: ['GET'])]
    public function events(Request $request, #[CurrentUser] Admin $admin): JsonResponse
    {
        $this->assertManager($admin);
        $type = self::query($request, 'type');
        if ($type !== null && $type !== '' && !isset(self::EVENT_TYPES[$type])) {
            throw ApiException::validation(['type' => 'Type inconnu.'], 'Type inconnu.');
        }
        $limit = self::positiveInt($request, 'limit') ?? self::EVENTS_PAGE;
        $limit = max(1, min(100, $limit));
        $list = $this->events->latest(
            $limit + 1,
            self::positiveInt($request, 'before'),
            self::positiveInt($request, 'contactId'),
            $type !== null && $type !== '' ? self::EVENT_TYPES[$type] : [],
        );
        $hasMore = \count($list) > $limit;
        $list = \array_slice($list, 0, $limit);
        // Sens de chaque fiche citée, pour ouvrir la bonne page (une fiche supprimée n'en a plus)
        $ids = array_values(array_unique(array_filter(array_map(static fn (GestionEvent $e) => $e->getContactId(), $list))));
        $kinds = [];
        foreach ($ids === [] ? [] : $this->contacts->findBy(['id' => $ids]) as $contact) {
            $kinds[(int) $contact->getId()] = $contact->getKind();
        }

        return ApiJson::noStore([
            'events'     => array_map(static fn (GestionEvent $event): array => [
                'id'        => (string) $event->getId(),
                'at'        => ContactBook::at($event->getAt()),
                'actor'     => $event->getActorName(),
                'action'    => $event->getAction(),
                'label'     => $event->getLabel(),
                'contactId' => $event->getContactId() !== null ? (string) $event->getContactId() : null,
                'contactKind' => $kinds[$event->getContactId() ?? 0] ?? null,
                'amount'    => $event->getAmount(),
            ], $list),
            'nextBefore' => $hasMore && $list !== [] ? (string) end($list)->getId() : null,
        ]);
    }

    private static function query(Request $request, string $name): ?string
    {
        $value = $request->query->all()[$name] ?? null;

        return \is_string($value) ? trim($value) : null;
    }

    private static function positiveInt(Request $request, string $name): ?int
    {
        $value = self::query($request, $name);
        if ($value === null || $value === '') {
            return null;
        }
        if (!ctype_digit($value) || \strlen($value) > 9 || (int) $value < 1) {
            throw ApiException::validation([$name => 'Nombre invalide.'], 'Nombre invalide.');
        }

        return (int) $value;
    }

    private function assertManager(Admin $admin): void
    {
        if (!$admin->isSuperAdmin()) {
            throw ApiException::forbidden('Réservé au gérant et au propriétaire.');
        }
    }
}
