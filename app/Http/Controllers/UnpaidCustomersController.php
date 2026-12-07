<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Payment;
use App\Models\Zone;
use App\Services\ManuscriptPreRunReviewService;
use App\Services\PaymentReminderService;
use App\Services\ZoneService;
use App\Support\BusinessTimezone;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Not paid yet" (owner, 2026-11-28): the customers who have not paid a
 * month's bill, live — before, not after, the next manuscript is generated.
 * The list itself is App\Services\ManuscriptPreRunReviewService::
 * unpaidForBillMonth(), the same rule the next manuscript run applies.
 *
 * A role limited to its own zones sees only the zones it covers.
 */
class UnpaidCustomersController extends Controller
{
    private const int PER_PAGE = 25;

    public function __construct(
        private readonly ManuscriptPreRunReviewService $review,
        private readonly ZoneService $zones,
        private readonly PaymentReminderService $reminders,
        private readonly TenantContext $context,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewUnpaid', Payment::class);

        $currentMonth = BusinessTimezone::currentPeriod();
        $month = $request->string('month')->toString();

        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $month > $currentMonth) {
            $month = $currentMonth;
        }

        $zoneUuid = $request->string('zone_uuid')->toString() ?: null;
        $picked = $zoneUuid !== null ? $this->zones->all()->firstWhere('uuid', $zoneUuid)?->id : null;

        if ($picked !== null && ! $this->context->coversZone($picked)) {
            $picked = null;
        }

        $zoneUuid = $picked !== null ? $zoneUuid : null;
        // Nothing picked: everything for an office role, their own zones for a zone-limited one.
        $zoneIds = $picked ?? $this->context->zoneIds;

        $requestedTab = $request->string('tab')->toString();
        $tab = in_array($requestedTab, ['pending', 'owing'], true) ? $requestedTab : 'unpaid';
        $search = trim($request->string('search')->toString());
        $notReminded = $request->boolean('not_reminded');

        $result = $this->review->unpaidForBillMonth($month, $zoneIds);

        $rows = collect($result[$tab]);

        // Reminders about this month's bill (owner, 2026-12-07) — only for
        // the month still open, to customers still owing something.
        $canRemind = $month === $currentMonth && $tab !== 'pending' && $this->context->can('payments.send_reminder');
        $customersByUuid = Customer::query()->whereIn('uuid', $rows->pluck('uuid'))->get(['id', 'uuid', 'name', 'phone', 'branch_id'])->keyBy('uuid');
        $reminded = $this->reminders->lastReminders($customersByUuid->pluck('id')->all(), $month);
        $rows = $rows->map(fn (array $row): array => [
            ...$row,
            'reminded' => $reminded->get($customersByUuid->get($row['uuid'])?->id),
        ]);

        if ($notReminded) {
            $rows = $rows->filter(fn (array $row): bool => $row['reminded'] === null);
        }

        if ($search !== '') {
            $needle = Str::lower($search);
            $rows = $rows->filter(fn (array $row): bool => Str::contains(Str::lower($row['name'].' '.$row['phone'].' '.$row['account_code']), $needle));
        }

        $page = max(1, $request->integer('page', 1));
        $paginator = new LengthAwarePaginator(
            // The WhatsApp link only for the rows on screen (it is a full message each).
            $rows->forPage($page, self::PER_PAGE)->map(function (array $row) use ($canRemind, $customersByUuid, $month): array {
                $customer = $customersByUuid->get($row['uuid']);

                return [
                    ...$row,
                    'reminder_url' => $canRemind && $customer !== null
                        ? $this->reminders->whatsappLink($customer, $this->reminders->compose(
                            $customer, $month, $row['owed'], $row['paid_amount'] ?? '0.00', $row['amount_due'] !== null,
                        ))
                        : null,
                ];
            })->values(),
            $rows->count(),
            self::PER_PAGE,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return Inertia::render('Payments/Unpaid', [
            'month' => $month,
            'currentMonth' => $currentMonth,
            'filters' => ['zone_uuid' => $zoneUuid, 'tab' => $tab, 'search' => $search !== '' ? $search : null, 'not_reminded' => $notReminded],
            'summary' => $result['summary'],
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
            // Only for the month still open — a past month is closed (owner, 2026-11-28).
            'canRecordPayment' => $month === $currentMonth && $this->context->can('payments.create'),
            'canRemind' => $canRemind,
        ]);
    }
}
