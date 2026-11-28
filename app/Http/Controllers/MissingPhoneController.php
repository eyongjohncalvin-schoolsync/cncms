<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Zone;
use App\Services\MissingPhoneService;
use App\Services\ZoneService;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Missing phone number" (owner, 2026-11-28): active customers with no
 * usable WhatsApp number, per zone, so agents collect numbers and more
 * bills go out on WhatsApp instead of paper (App\Services\MissingPhoneService).
 * Anyone who may see customers may see it; a zone-limited role sees only
 * the zones it covers.
 */
class MissingPhoneController extends Controller
{
    private const int PER_PAGE = 25;

    public function __construct(
        private readonly MissingPhoneService $missingPhones,
        private readonly ZoneService $zones,
        private readonly TenantContext $context,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Customer::class);

        $zoneUuid = $request->string('zone_uuid')->toString() ?: null;
        $picked = $zoneUuid !== null ? $this->zones->all()->firstWhere('uuid', $zoneUuid)?->id : null;

        if ($picked !== null && ! $this->context->coversZone($picked)) {
            $picked = null;
        }

        $zoneUuid = $picked !== null ? $zoneUuid : null;
        $search = trim($request->string('search')->toString());

        $result = $this->missingPhones->forZones($picked ?? $this->context->zoneIds);
        $rows = collect($result['customers']);

        if ($search !== '') {
            $needle = Str::lower($search);
            $rows = $rows->filter(fn (array $row): bool => Str::contains(Str::lower($row['name'].' '.$row['account_code'].' '.($row['location'] ?? '')), $needle));
        }

        $page = max(1, $request->integer('page', 1));
        $paginator = new LengthAwarePaginator(
            $rows->forPage($page, self::PER_PAGE)->values(),
            $rows->count(),
            self::PER_PAGE,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return Inertia::render('Customers/MissingPhone', [
            'filters' => ['zone_uuid' => $zoneUuid, 'search' => $search !== '' ? $search : null],
            'summary' => $result['summary'],
            'zoneCounts' => $result['zones'],
            'customers' => [
                'data' => $paginator->items(),
                'links' => $paginator->linkCollection()->toArray(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'last_page' => $paginator->lastPage(),
                ],
            ],
            'zones' => $this->zones->all()
                ->filter(fn (Zone $zone): bool => $this->context->coversZone($zone->id))
                ->map(fn (Zone $zone): array => ['uuid' => $zone->uuid, 'name' => $zone->name])
                ->values()
                ->all(),
            'canEdit' => $this->context->can('customers.update'),
        ]);
    }
}
