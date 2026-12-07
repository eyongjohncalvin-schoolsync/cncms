<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exports\ManuscriptRegisterExport;
use App\Models\BillBatch;
use App\Models\BillBatchFile;
use App\Models\CommandRun;
use App\Models\Customer;
use App\Models\Manuscript;
use App\Models\Message;
use App\Services\BillNotificationService;
use App\Services\ManuscriptGenerationBatchService;
use App\Services\ManuscriptPreRunReviewService;
use App\Services\ManuscriptRunAlertService;
use App\Services\ManuscriptService;
use App\Services\SendQueueService;
use App\Services\ZoneCoverageService;
use App\Services\ZoneService;
use App\Support\ResolvesCommandRunBatchProgress;
use App\Support\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * Web (session-auth, Inertia) counterpart to Api\ManuscriptController — same
 * ManuscriptService, rendered as Inertia pages instead of JSON. See
 * web-admin-spec.md section 3.8.
 */
class ManuscriptController extends Controller
{
    use ResolvesCommandRunBatchProgress;

    public function __construct(
        private readonly ManuscriptService $manuscripts,
        private readonly ZoneService $zones,
        private readonly BillNotificationService $billNotifications,
        private readonly ManuscriptGenerationBatchService $batches,
        private readonly ManuscriptPreRunReviewService $preRunReview,
    ) {}

    public function index(Request $request): InertiaResponse
    {
        $this->authorize('viewAny', Manuscript::class);

        $filters = $request->only(['period', 'zone_uuid', 'status', 'search']);
        $period = (string) ($filters['period'] ?? now()->format('Y-m'));

        $paginated = $this->manuscripts->list($filters, 25);

        // Archived customers are out of the register (ManuscriptRepository::scoped()).
        // A new collection, never through() (it rewrites the items in place): the
        // paginator may be the cached object itself (ManuscriptService::list()).
        $paginated = (clone $paginated)->setCollection($paginated->getCollection()->map(fn (Manuscript $manuscript): array => $this->shapeRow($manuscript)));

        return Inertia::render('Manuscripts/Index', [
            'period' => $period,
            'filters' => $filters,
            'manuscripts' => $this->paginatorProps($paginated),
            'summary' => $this->manuscripts->summary($filters),
            'zones' => $this->zones->all(),
            // Asynchronous bill-generation runs for this period (owner's
            // 2026-08-30 ask — App\Services\BillBatchService). Polled from
            // the page with router.reload({ only: ['billBatches'] }) while
            // any run is still queued/processing.
            'billBatches' => $this->billBatchesForPeriod($period),
            // Bills of these zones would print no collector — warned before generating.
            'uncoveredZones' => app(ZoneCoverageService::class)->uncoveredZoneCount(),
            // Which bills to print — the counts behind each choice, loaded
            // only when the Generate Bills dialog opens (owner, 2026-11-28).
            'billDelivery' => Inertia::optional(fn (): array => $this->manuscripts->billDeliverySplit($filters)),
            // Manuscript runs waiting for someone (owner, 2026-11-30).
            'waitingRuns' => app(ManuscriptRunAlertService::class)->waiting(app(TenantContext::class)),
        ]);
    }

    /**
     * One register row.
     *
     * @return array<string, mixed>
     */
    private function shapeRow(Manuscript $manuscript): array
    {
        return [
            'customer_uuid' => $manuscript->customer->uuid,
            'customer_name' => $manuscript->customer->name,
            'customer_code' => substr($manuscript->customer->uuid, 0, 8),
            'phone' => $manuscript->customer->phone,
            'zone_name' => $manuscript->customer->zone?->name,
            'level' => $manuscript->customer->level,
            'bill' => $manuscript->bill,
            'total_arrears' => $manuscript->total_arrears,
            'credit' => $manuscript->credit,
            'total_bill' => $manuscript->total_bill,
            'payment_expiration' => $manuscript->payment_expiration?->toDateString(),
            'prepaid_months_remaining' => (int) $manuscript->prepaid_months_remaining,
            'prepaid_rate' => $manuscript->prepaid_rate,
            // Free months (installation phase 2): what the free services
            // would have cost — the register shows FREE, not PREPAID.
            'free_value' => (string) $manuscript->free_value,
            // Bill cancellations (2026-12-06): what came off this bill — CANCELLED / corrected.
            'cancelled_value' => (string) $manuscript->cancelled_value,
            'needs_resend' => (bool) $manuscript->needs_resend,
            'period' => $manuscript->period,
            'status' => $manuscript->customer->status,
            // Built from THIS row's own manuscript (not necessarily the
            // customer's latest) so the wa.me link matches exactly what's
            // displayed on this row — see BillNotificationService::waLink()'s
            // optional $manuscript parameter.
            'wa_link' => $this->billNotifications->waLink($manuscript->customer, $manuscript),
        ];
    }

    /**
     * The period's bill-generation runs, newest first, with per-file
     * download links — feeds the "Bills" surface on Manuscripts/Index.tsx.
     *
     * @return array<int, array<string, mixed>>
     */
    private function billBatchesForPeriod(string $period): array
    {
        return BillBatch::query()
            ->visible()
            ->with('files')
            ->where('period', $period)
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (BillBatch $batch): array => [
                'uuid' => $batch->uuid,
                'status' => $batch->status,
                'period' => $batch->period,
                'density' => $batch->density,
                'template' => $batch->template,
                'total_bills' => $batch->total_bills,
                'total_zones' => $batch->total_zones,
                'delivery' => $batch->filters['delivery'] ?? ManuscriptService::DELIVERY_ALL,
                'error_message' => $batch->error_message,
                'created_at' => $batch->created_at,
                'completed_at' => $batch->completed_at,
                'files' => $batch->files
                    ->sortBy(fn (BillBatchFile $file): string => match ($file->kind) {
                        'bulk' => '0',
                        'zip' => '1',
                        default => '2'.mb_strtolower($file->zone_name ?? ''),
                    })
                    ->map(fn (BillBatchFile $file): array => [
                        'uuid' => $file->uuid,
                        'kind' => $file->kind,
                        'zone_name' => $file->zone_name,
                        'bill_count' => $file->bill_count,
                        'page_count' => $file->page_count,
                        'size_bytes' => $file->size_bytes,
                        'download_url' => route('manuscripts.bills.download', [$batch->uuid, $file->uuid]),
                    ])
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    /**
     * The monthly billing register, downloadable as either a PDF or an Excel
     * workbook (?format=xlsx) — one branch, one policy gate, one
     * throttle:exports ceiling. Both formats are fed the IDENTICAL
     * ManuscriptService::exportData() result (same rows, same period/zone/
     * status/search filtering), so the PDF and the spreadsheet can never
     * disagree.
     *
     * The PDF branch raises PHP's memory_limit and execution time for the
     * duration of this one request: dompdf's layout of the full register
     * (one row per customer — hundreds of rows for a real tenant) blows
     * past the default 128M / 30s. The API sibling
     * (Api\ManuscriptController::export()) already did this; this web
     * variant historically omitted it, which is exactly why the "Export"
     * link 500'd — the reported break.
     */
    public function export(Request $request): Response
    {
        $this->authorize('export', Manuscript::class);

        $filters = $request->only(['period', 'zone_uuid', 'status', 'search']);

        $data = $this->manuscripts->exportData($filters);

        if ($request->query('format') === 'xlsx') {
            return Excel::download(
                new ManuscriptRegisterExport($data),
                'manuscript-'.$data['period'].'.xlsx',
            );
        }

        ini_set('memory_limit', '1024M');
        set_time_limit(120);

        // Register orientation is an admin choice, defaulting to portrait —
        // portrait fits more customer rows per page, which is what the owner
        // wants for the monthly register; landscape stays available for the
        // wider view. Fed to both dompdf's paper setup and the blade (which
        // switches its fixed column widths on it). A hand-crafted value other
        // than the two allowed is a hard 422 rather than a silent coercion.
        $orientation = (string) $request->query('orientation', 'portrait');
        abort_unless(in_array($orientation, ['portrait', 'landscape'], true), 422, 'orientation must be portrait or landscape.');

        return Pdf::loadView('pdf.manuscript', [...$data, 'orientation' => $orientation])
            ->setPaper('a4', $orientation)
            ->stream('manuscript-'.$data['period'].'.pdf');
    }

    /**
     * "Run Manuscript Calculation" (web-admin-spec.md section 3.8, gated
     * admin/super only via ManuscriptPolicy::calculate()) — the manual
     * trigger. Per task-scheduler.md section 4.1, this dispatches the same
     * chunked, queued Bus::batch() mechanism the scheduled path uses
     * (thousands-of-customers robustness applies to a manually-triggered
     * run exactly as much as a scheduled one), rather than running
     * manuscript:calculate synchronously inline in this request.
     *
     * **Stage 3 (task-scheduler.md's 2026-08-27 "manual/scheduled
     * convergence" addendum) flips this to autoPublish=false** — manual and
     * scheduled runs now land on the IDENTICAL pending_review -> Publish
     * gate; this button no longer commits immediately the instant its batch
     * finishes computing. What used to be "only the review gate stays
     * scheduled-path-only" is no longer true: only the EXECUTION mechanism
     * (chunking, Bus::batch()) was ever meant to be shared unconditionally;
     * per the completed architecture deliberation, the review gate itself
     * converges too, since "the reviewer already stood there and clicked
     * Run" is not actually a substitute for "the reviewer looked at the
     * computed numbers" — those are two different acts. See
     * App\Services\ManuscriptGenerationBatchService.
     *
     * Redirects to the new one-click review screen
     * (Manuscripts/RunReview.tsx, runReview() below) keyed on the
     * CommandRun this dispatch() just created, rather than back to the
     * Manuscripts index — the admin is standing there waiting for a run
     * they just triggered, which is a different need from Settings >
     * Command Runs' "review a run from hours ago" surface.
     *
     * `confirmed_rerun` (task-scheduler.md's 2026-08-27 "already safely
     * runnable" guard addendum): App\Services\ManuscriptRerunGuard refuses
     * dispatch() when a PUBLISHED run already exists for $period unless this
     * is explicitly true — validated as a real boolean below (`sometimes`,
     * `boolean`; a plain truthy string like "yes" is rejected) rather than
     * accepted as loose truthiness, since this flag consciously bypasses a
     * safety check. Distinct from — and stacked on top of —
     * idx_command_runs_period_inflight's existing simultaneous-run lock,
     * which this endpoint was already subject to and remains subject to.
     */
    public function calculate(Request $request): RedirectResponse
    {
        $this->authorize('calculate', Manuscript::class);

        // 2026-08-28 correction (business-rules.md section 2): triggered
        // near month-end, this run governs the UPCOMING month, not the one
        // it's clicked in — see ManuscriptCalculate's identical comment.
        $period = (string) $request->input('period', now()->addMonthNoOverflow()->format('Y-m'));

        // A bad/mistyped period reaching this endpoint previously ran and
        // auto-published billing for the ENTIRE tenant against that literal
        // string (dispatch() with no $customerIds resolves every customer) —
        // a stray future period (e.g. "2031-02") fabricated real, non-frozen
        // manuscript rows for every customer, corrupting BillNotificationService's
        // "latest manuscript" for all of them at once. Mirrors
        // StoreArrearsAdjustmentRequest's target_period validation (format +
        // not-in-the-future) since the same invariant applies here — except
        // "future" now means "beyond the upcoming month", since generating
        // next month's bill in advance is the NORMAL case, not a mistake.
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) || $period > now()->addMonthNoOverflow()->format('Y-m')) {
            return redirect()->back()->with('error', "Invalid period \"{$period}\" — expected format YYYY-MM, and it cannot be beyond next month.");
        }

        $validated = $request->validate([
            'confirmed_rerun' => ['sometimes', 'boolean'],
        ]);

        $run = $this->batches->dispatch(
            $period,
            scheduledTask: null,
            autoPublish: false,
            actingUserId: Auth::id(),
            override: (bool) ($validated['confirmed_rerun'] ?? false),
        );

        return redirect()->route('manuscripts.runs.show', $run)
            ->with('success', "Manuscript calculation for {$period} started — review and publish it below once it finishes computing.");
    }

    /**
     * The new, lightweight "just-triggered, watch it compute, then review
     * and publish" screen reachable in one click from Manuscripts/Index.tsx
     * (task-scheduler.md's 2026-08-27 stage 3 addendum) — deliberately NOT
     * a redirect to Settings > Command Runs, which is built for reviewing a
     * run from hours ago, not standing there watching one an admin just
     * kicked off.
     *
     * Renders the identical `computed_result_summary`/`batch_progress` shape
     * SettingsCommandRunController::index() already produces per row (same
     * field names, so the frontend's extracted ManuscriptRunSummary
     * component and its batch-progress polling logic work unchanged here) —
     * just for the single $run this page is keyed on instead of a
     * paginated list.
     *
     * Gated to the same ability as triggering the run at all
     * (ManuscriptPolicy::calculate()) rather than CommandRunPolicy::viewAny()
     * — this is that same action's own follow-through screen, not a general
     * command-run browsing surface.
     */
    public function runReview(CommandRun $run): InertiaResponse
    {
        $this->authorize('calculate', Manuscript::class);

        abort_unless($run->command === 'manuscript:calculate', 404);

        $batchProgressById = $this->batchProgress($run->batch_id ? [$run->batch_id] : []);

        return Inertia::render('Manuscripts/RunReview', [
            'run' => [
                'uuid' => $run->uuid,
                'command' => $run->command,
                'period' => $run->period,
                'ran_at' => $run->ran_at,
                'metadata' => $run->metadata,
                'status' => $run->status,
                'computed_result_summary' => $run->computed_result['summary'] ?? null,
                'batch_progress' => $batchProgressById[$run->batch_id] ?? null,
                'published_at' => $run->published_at,
            ],
            // The full per-customer preview of what Publish would commit —
            // the computed figures sit on the run's computed_result already,
            // just never surfaced before. Only present once a run is
            // computed (pending_review / published); null while still queued.
            'computed_rows' => $this->computedRows($run),
            'canPublish' => Auth::user()?->can('publish', CommandRun::class) ?? false,
        ]);
    }

    /**
     * Joins `command_runs.computed_result['customers']` (keyed by
     * customer_id) with customer name/zone/phone so RunReview.tsx can render
     * a scannable, filterable table of exactly what Publish will write —
     * the missing "preview before you commit" step. Returns null when the
     * run hasn't produced a computed_result yet.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function computedRows(CommandRun $run): ?array
    {
        $customers = $run->computed_result['customers'] ?? null;

        if (! is_array($customers) || $customers === []) {
            return null;
        }

        $byId = Customer::query()
            ->with('zone')
            ->whereIn('id', array_map('intval', array_keys($customers)))
            ->get()
            ->keyBy('id');

        return collect($customers)
            ->map(function (array $entry, int|string $customerId) use ($byId): array {
                $customer = $byId->get((int) $customerId);
                $a = $entry['attributes'] ?? [];

                return [
                    'customer_uuid' => $customer?->uuid,
                    'customer_name' => $customer?->name ?? "#{$customerId}",
                    'customer_code' => $customer ? substr($customer->uuid, 0, 8) : null,
                    'phone' => $customer?->phone,
                    'zone_name' => $customer?->zone?->name,
                    'level' => $customer?->level,
                    'status' => $customer?->status,
                    'is_frozen' => (bool) ($entry['is_frozen'] ?? false),
                    'bill' => $a['bill'] ?? null,
                    'total_arrears' => $a['total_arrears'] ?? null,
                    'credit' => $a['credit'] ?? null,
                    'total_bill' => $a['total_bill'] ?? null,
                    'payment_expiration' => $a['payment_expiration'] ?? null,
                    'prepaid_months_remaining' => (int) ($a['prepaid_months_remaining'] ?? 0),
                    'free_value' => $a['free_value'] ?? '0.00',
                    'payments_applied' => count($entry['processed_payment_ids'] ?? []),
                    'adjustments_applied' => count($entry['processed_adjustment_ids'] ?? []),
                ];
            })
            ->sortBy('customer_name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * The pre-run "who hasn't paid" review list (UX deliberation pass — see
     * App\Services\ManuscriptPreRunReviewService's class doc for the exact
     * flagging rule). Deliberately its own on-demand JSON endpoint rather
     * than data baked into index()'s Inertia props — this is the "review
     * before you click Run" step, called only when an admin actually opens
     * that review, not on every Manuscripts/Index.tsx page load. Gated to
     * the identical ability as the run trigger itself
     * (ManuscriptPolicy::calculate() — "whatever role may run the
     * calculation may also preview who it will flag"), not a new,
     * separately-drifting permission tier.
     *
     * Response shape:
     * {
     *   "period": "YYYY-MM",
     *   "summary": {"count": int, "total_exposure": "1234.56"},
     *   "customers": [
     *     {
     *       "uuid": string, "name": string,
     *       "zone_uuid": string|null, "zone_name": string|null,
     *       "phone": string|null, "bill": "2500.00",
     *       "last_payment_date": "YYYY-MM-DD"|null
     *     }, ...
     *   ]
     * }
     */
    public function preRunReview(Request $request): JsonResponse
    {
        $this->authorize('calculate', Manuscript::class);

        // Matches calculate()'s own default/guard — this previews who WOULD
        // be flagged by the run that's about to happen, which governs the
        // upcoming month (2026-08-28 correction, business-rules.md section 2).
        $period = (string) $request->input('period', now()->addMonthNoOverflow()->format('Y-m'));

        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) || $period > now()->addMonthNoOverflow()->format('Y-m')) {
            return response()->json([
                'message' => "Invalid period \"{$period}\" — expected format YYYY-MM, and it cannot be beyond next month.",
            ], 422);
        }

        $zoneUuid = $request->string('zone_uuid')->toString() ?: null;
        $zoneId = $zoneUuid !== null ? $this->zones->findOrFail($zoneUuid)->id : null;

        // Owner, 2026-11-30: the flagged count alone read like the customer
        // total. Say how many the run bills, and whether a run for the
        // period is already waiting (it blocks a new one).
        $willBill = Customer::query()
            ->where('status', 'active')
            ->billed()
            ->when($zoneId !== null, fn ($query) => $query->where('zone_id', $zoneId))
            ->count();

        $waitingRun = collect(app(ManuscriptRunAlertService::class)->waiting(app(TenantContext::class)))->firstWhere('period', $period);

        return response()->json([
            'period' => $period,
            'will_bill' => $willBill,
            'waiting_run' => $waitingRun,
            ...$this->preRunReview->reviewList($period, $zoneId),
        ]);
    }

    /**
     * The "large-count" companion to preRunReview() above (task-scheduler.md's
     * 2026-08-27 stage 3 addendum): a full, paginated, zone-filterable board
     * for the same flagged-customer list, in the SAME
     * Disconnections/Index.tsx-style shape — reached via the pre-run review
     * modal/panel's "Review full list" link when the flagged count is too
     * large to render inline. Opened in a NEW browser tab from that link
     * (window.open, not an Inertia visit) so the originating modal/panel's
     * already-fetched state stays alive while the admin works through this
     * list.
     *
     * Deliberately in-memory pagination over ManuscriptPreRunReviewService::
     * reviewList()'s already-computed flagged collection, not a paginated
     * Eloquent query — that service's own flagging logic (credit/prepaid-
     * window exclusion) isn't expressible as a single SQL WHERE clause, and
     * this tenant's real scale (~550 customers total, so at most that many
     * flagged) keeps computing the full list up front cheap. Reuses
     * paginatorProps() below for the same {data, links, meta} shape every
     * other paginated Inertia page on this app already sends.
     */
    public function preRunReviewFull(Request $request): InertiaResponse
    {
        $this->authorize('calculate', Manuscript::class);

        // Matches calculate()'s own default/guard — see preRunReview()'s
        // identical comment (2026-08-28 correction).
        $period = (string) $request->input('period', now()->addMonthNoOverflow()->format('Y-m'));

        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) || $period > now()->addMonthNoOverflow()->format('Y-m')) {
            return redirect()->route('manuscripts.index')->with('error', "Invalid period \"{$period}\" — expected format YYYY-MM, and it cannot be beyond next month.");
        }

        $zoneUuid = $request->string('zone_uuid')->toString() ?: null;
        $zoneId = $zoneUuid !== null ? $this->zones->findOrFail($zoneUuid)->id : null;

        $result = $this->preRunReview->reviewList($period, $zoneId);

        $perPage = 25;
        $page = max(1, (int) $request->input('page', 1));
        $items = collect($result['customers']);

        $paginator = new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return Inertia::render('Manuscripts/PreRunReviewList', [
            'period' => $period,
            'filters' => ['zone_uuid' => $zoneUuid],
            'summary' => $result['summary'],
            'customers' => $this->paginatorProps($paginator),
            'zones' => $this->zones->all(),
        ]);
    }

    /**
     * Records that a manual WhatsApp bill reminder was sent to $customer
     * (bill-notifications.md section 6.2 / web-admin-spec.md section 3.8's
     * "Send Bill" action). The actual send is entirely client-side — the
     * browser opens the wa.me link itself (Manuscripts/Index.tsx's plain
     * `<a target="_blank">`, no backend round-trip needed to do that part)
     * — this endpoint exists solely to log a `messages` row so there's a
     * record "we reminded this customer", fired via a fire-and-forget
     * router.post() alongside the link opening.
     *
     * Status is deliberately 'link_opened', not 'sent' or 'delivered':
     * a human clicking a wa.me link and then actually typing/sending from
     * their own WhatsApp session is outside this system's visibility —
     * claiming a delivery status we can't verify would be dishonest.
     */
    public function sendBill(Customer $customer): RedirectResponse
    {
        $this->authorize('sendBill', Manuscript::class);

        // A bill reminder is only ever sent to an ACTIVE customer (owner
        // decision, 2026-08) — a disconnected/suspended/passive customer is
        // frozen with a 0 total_bill. Refuse here the same way
        // CustomerController::printBill() refuses the printed slip, and do
        // NOT log a `messages` row claiming we reminded them. BillNotificationService
        // ::composeMessage() also guards this, but we want a status-specific
        // flash rather than the generic "no manuscript" one below.
        if ($customer->status !== 'active') {
            return redirect()->back()->with('error', "Bills are only sent for active customers. {$customer->name} is {$customer->status}.");
        }

        $content = $this->billNotifications->composeMessage($customer);

        if ($content === null) {
            return redirect()->back()->with('error', $customer->latestManuscript !== null
                ? "{$customer->name} has nothing to pay this month (free, prepaid or covered by credit) — no reminder sent."
                : "No manuscript found for {$customer->name} yet — nothing to remind them about.");
        }

        Message::create([
            'customer_id' => $customer->id,
            'content' => $content,
            'channel' => 'whatsapp',
            'status' => 'link_opened',
            'type' => 'bill_reminder',
        ]);

        // The month's bill leaves the "To send" list once it's been sent.
        if ($customer->latestManuscript !== null) {
            app(SendQueueService::class)->recordBillSent(
                $customer->latestManuscript,
                request()->user(),
                'whatsapp_manual',
                $this->billNotifications->normalizedPhone($customer),
            );
        }

        return redirect()->back()->with('success', "Bill reminder logged for {$customer->name}.");
    }

    /**
     * @return array{data: array<int, array<string, mixed>>, links: array<int, array{url: ?string, label: string, active: bool}>, meta: array{current_page: int, per_page: int, total: int, last_page: int}}
     */
    private function paginatorProps(LengthAwarePaginator $paginator): array
    {
        $array = $paginator->toArray();

        return [
            'data' => $array['data'],
            'links' => $array['links'],
            'meta' => [
                'current_page' => $array['current_page'],
                'per_page' => $array['per_page'],
                'total' => $array['total'],
                'last_page' => $array['last_page'],
            ],
        ];
    }
}
