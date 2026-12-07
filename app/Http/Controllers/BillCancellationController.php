<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\RejectBillCancellationRequest;
use App\Http\Requests\StoreBillCancellationRequest;
use App\Models\BillCancellation;
use App\Models\Customer;
use App\Models\Manuscript;
use App\Services\BillCancellationService;
use App\Services\ManuscriptRunLockService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cancelling a customer's bill sent by mistake (owner, 2026-12-06): asked
 * for on the customer page, decided here or there.
 * App\Services\BillCancellationService does the work.
 */
class BillCancellationController extends Controller
{
    public function __construct(
        private readonly BillCancellationService $cancellations,
    ) {}

    /**
     * The approvals list: what waits for a decision, the rest after it, and
     * what was cancelled off this month's bills.
     */
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', BillCancellation::class);

        $status = $request->string('status')->toString();
        $status = in_array($status, ['open', 'approved', 'rejected', 'all'], true) ? $status : 'open';
        $period = app(ManuscriptRunLockService::class)->currentPeriod();

        $paginated = BillCancellation::query()
            ->with(['customer', 'requestedBy', 'approvedBy', 'secondApprovedBy', 'rejectedBy'])
            ->forBranch(TenantContext::currentBranchId())
            ->when($status === 'open', fn ($query) => $query->whereIn('status', BillCancellation::OPEN_STATUSES))
            ->when(in_array($status, ['approved', 'rejected'], true), fn ($query) => $query->where('status', $status))
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (BillCancellation $cancellation): array => $this->cancellations->row($cancellation, $request->user()));

        return Inertia::render('BillCancellations/Index', [
            'status' => $status,
            'cancellations' => $paginated,
            'month' => [
                'label' => BillCancellationService::monthLabel($period),
                'cancelled' => bcadd((string) Manuscript::query()->forBranch(TenantContext::currentBranchId())->where('period', $period)->sum('cancelled_value'), '0', 2),
                'bills' => Manuscript::query()->forBranch(TenantContext::currentBranchId())->where('period', $period)->where('cancelled_value', '>', 0)->count(),
            ],
            'second_approval_above' => BillCancellationService::threshold(),
        ]);
    }

    public function store(StoreBillCancellationRequest $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validated();
        $partial = $validated['type'] === 'partial';

        $cancellation = $this->cancellations->request(
            $customer,
            $validated['from_period'],
            $partial ? $validated['from_period'] : $validated['to_period'],
            $partial ? number_format((float) $validated['amount'], 2, '.', '') : null,
            $validated['reason'],
            $request->user(),
        );

        return back()->with('success', "Bill cancellation of {$cancellation->total} FCFA asked for. Someone else must approve it.");
    }

    public function approve(Request $request, BillCancellation $billCancellation): RedirectResponse
    {
        $this->authorize('approve', $billCancellation);

        try {
            $cancellation = $this->cancellations->approve($billCancellation, $request->user());
        } catch (ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        return back()->with('success', $cancellation->status === BillCancellation::STATUS_PENDING_SECOND_APPROVAL
            ? 'First approval recorded — above the threshold, a second approver must approve it too.'
            : 'Bill cancelled. The bill is worked out again; a bill already sent goes back on the list to send.');
    }

    public function reject(RejectBillCancellationRequest $request, BillCancellation $billCancellation): RedirectResponse
    {
        $this->cancellations->reject($billCancellation, $request->user(), $request->validated('reason'));

        return back()->with('success', 'Bill cancellation rejected.');
    }
}
