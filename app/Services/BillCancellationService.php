<?php

declare(strict_types=1);

namespace App\Services;

use App\Auth\Permission;
use App\Models\ArrearsAdjustment;
use App\Models\BillCancellation;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FreeMonthGrant;
use App\Models\Manuscript;
use App\Models\User;
use App\Support\Billing\FreeMonthPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancelling a customer's bill sent by mistake (owner, 2026-12-06) — the
 * only writer of App\Models\BillCancellation (see its class doc).
 *
 *  - request(): the whole bill of one or more open months ("bill them from
 *    February"), or part of one month's bill; worked out against what those
 *    months charge, never overlapping another live cancellation.
 *  - approve(): maker ≠ checker (App\Policies\BillCancellationPolicy);
 *    above companies.arrears_second_approval_threshold a second, final
 *    approver. Once approved, every month already generated from the first
 *    cancelled month on is worked out again (the month's charge — and so
 *    the collectors' target — drops), and a bill already sent that changed
 *    goes back on the "not sent" lists (manuscripts.needs_resend).
 *  - Only open months: a closed month's bill is corrected with an arrears
 *    adjustment.
 */
class BillCancellationService
{
    public function __construct(
        private readonly ManuscriptRunLockService $lock,
        private readonly FreeMonthGrantService $grants,
        private readonly ActionAlertService $actionAlerts,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Asks to cancel the bill of $from..$to — the whole bill when $amount is
     * null, else $amount off the one month ($from = $to).
     */
    public function request(Customer $customer, string $from, string $to, ?string $amount, string $reason, User $actor): BillCancellation
    {
        $current = $this->lock->currentPeriod();

        if ($from < $current) {
            throw ValidationException::withMessages(['from_period' => 'That month is closed. A closed bill is corrected with an arrears adjustment.']);
        }

        if ($to < $from) {
            throw ValidationException::withMessages(['to_period' => 'The last month cancelled cannot be before the first.']);
        }

        if (FreeMonthGrantService::monthsBetween($from, $to) + 1 > BillCancellation::MAX_MONTHS) {
            throw ValidationException::withMessages(['to_period' => 'At most '.BillCancellation::MAX_MONTHS.' months can be cancelled at once.']);
        }

        if ($amount !== null && $from !== $to) {
            throw ValidationException::withMessages(['amount' => 'Part of a bill is cancelled one month at a time.']);
        }

        return DB::transaction(function () use ($customer, $from, $to, $amount, $reason, $actor): BillCancellation {
            // One request at a time per customer: two must never both count the same months.
            Customer::query()->whereKey($customer->id)->lockForUpdate()->first();

            $overlapping = BillCancellation::query()
                ->live()
                ->where('customer_id', $customer->id)
                ->where('from_period', '<=', $to)
                ->where('to_period', '>=', $from)
                ->exists();

            if ($overlapping) {
                throw ValidationException::withMessages(['from_period' => 'Some of these months already have a cancellation asked for or given. Decide that one first.']);
            }

            $total = $this->totalFor($customer, $from, $to, $amount);

            if (bccomp($total, '0', 2) <= 0) {
                throw ValidationException::withMessages(['from_period' => 'Nothing is charged in those months — there is no bill to cancel.']);
            }

            $cancellation = BillCancellation::query()->create([
                'customer_id' => $customer->id,
                'from_period' => $from,
                'to_period' => $to,
                'amount' => $amount,
                'total' => $total,
                'reason' => $reason,
                'status' => BillCancellation::STATUS_PENDING_APPROVAL,
                'requested_by' => $actor->id,
            ]);

            $this->actionAlerts->alert(
                $this->actionAlerts->deciders(Permission::BillsCancelApprove->value, $cancellation->branch_id, $actor->id),
                'inbox.bill_cancellation',
                'warning',
                'Bill cancellation to approve',
                "{$customer->name}: {$total} FCFA, ".self::rangeLabel($from, $to),
                '/bill-cancellations',
                'bill_cancellation',
                $cancellation->uuid,
                $cancellation->branch_id,
            );

            return $cancellation;
        });
    }

    /**
     * BillCancellationPolicy::approve() has already checked the actor may
     * act at this stage.
     */
    public function approve(BillCancellation $cancellation, User $actor): BillCancellation
    {
        $result = DB::transaction(function () use ($cancellation, $actor): BillCancellation {
            $cancellation = BillCancellation::query()->lockForUpdate()->findOrFail($cancellation->id);

            if (! $cancellation->isOpen()) {
                throw ValidationException::withMessages(['status' => 'This cancellation has already been decided.']);
            }

            // Asked in one month, approved after it closed: that bill is final now.
            if ($cancellation->from_period < $this->lock->currentPeriod()) {
                throw ValidationException::withMessages([
                    'status' => 'The first month of this cancellation has closed since it was asked for. Reject it and ask again for the open months; a closed bill is corrected with an arrears adjustment.',
                ]);
            }

            // Decided at this stage: its "to approve" alerts stop asking.
            $this->notifications->resolveSource('bill_cancellation', $cancellation->uuid);

            if ($cancellation->status === BillCancellation::STATUS_PENDING_APPROVAL && $this->requiresSecondApproval($cancellation)) {
                $cancellation->update([
                    'approved_by' => $actor->id,
                    'approved_at' => now(),
                    'status' => BillCancellation::STATUS_PENDING_SECOND_APPROVAL,
                ]);

                return $cancellation;
            }

            $cancellation->update($cancellation->status === BillCancellation::STATUS_PENDING_APPROVAL
                ? ['approved_by' => $actor->id, 'approved_at' => now(), 'status' => BillCancellation::STATUS_APPROVED]
                : ['second_approved_by' => $actor->id, 'second_approved_at' => now(), 'status' => BillCancellation::STATUS_APPROVED]);

            $this->apply($cancellation);

            return $cancellation;
        });

        // Now waiting for the final approval: tell who can give it.
        if ($result->status === BillCancellation::STATUS_PENDING_SECOND_APPROVAL) {
            $this->actionAlerts->alert(
                $this->actionAlerts->deciders(Permission::BillsCancelApproveFinal->value, $result->branch_id)
                    ->reject(fn (User $user): bool => in_array($user->id, [(int) $result->requested_by, $actor->id], true)),
                'inbox.bill_cancellation',
                'warning',
                'Bill cancellation needs a second approval',
                "{$result->customer?->name}: {$result->total} FCFA, ".self::rangeLabel($result->from_period, $result->to_period).", approved once by {$actor->name}",
                '/bill-cancellations',
                'bill_cancellation',
                $result->uuid,
                $result->branch_id,
            );
        }

        return $result->fresh();
    }

    public function reject(BillCancellation $cancellation, User $actor, ?string $reason): BillCancellation
    {
        return DB::transaction(function () use ($cancellation, $actor, $reason): BillCancellation {
            $cancellation = BillCancellation::query()->lockForUpdate()->findOrFail($cancellation->id);

            if (! $cancellation->isOpen()) {
                throw ValidationException::withMessages(['status' => 'This cancellation has already been decided.']);
            }

            $this->notifications->resolveSource('bill_cancellation', $cancellation->uuid);

            $cancellation->update([
                'status' => BillCancellation::STATUS_REJECTED,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            return $cancellation;
        });
    }

    /**
     * What the customer page's "Cancel a bill" form needs: the open months
     * with what each charges, and whether a request goes to a second approver.
     *
     * @return array{can_request: bool, months: list<array{period: string, label: string, charge: string, generated: bool}>, second_approval_above: string, cancellations: list<array<string, mixed>>}
     */
    public function forCustomer(Customer $customer, User $viewer): array
    {
        $canRequest = $viewer->can('create', BillCancellation::class);
        $months = [];

        if ($canRequest) {
            $plan = FreeMonthPlan::forCustomer($customer);
            $generated = Manuscript::query()->where('customer_id', $customer->id)->where('period', '>=', $this->lock->currentPeriod())->get()->keyBy('period');

            for ($i = 0, $period = $this->lock->currentPeriod(); $i < BillCancellation::MAX_MONTHS; $i++, $period = FreeMonthGrant::addMonths($period, 1)) {
                $months[] = [
                    'period' => $period,
                    'label' => self::monthLabel($period),
                    'charge' => $this->chargeFor($customer, $period, $plan, $generated->get($period)),
                    'generated' => $generated->has($period),
                ];
            }
        }

        return [
            'can_request' => $canRequest,
            'months' => $months,
            'second_approval_above' => self::threshold(),
            'cancellations' => BillCancellation::query()
                ->with(['requestedBy', 'approvedBy', 'secondApprovedBy', 'rejectedBy'])
                ->where('customer_id', $customer->id)
                ->latest('id')
                ->get()
                ->map(fn (BillCancellation $cancellation): array => $this->row($cancellation, $viewer))
                ->all(),
        ];
    }

    /**
     * One request as the customer page and the approvals list show it.
     *
     * @return array<string, mixed>
     */
    public function row(BillCancellation $cancellation, User $viewer): array
    {
        return [
            'uuid' => $cancellation->uuid,
            'customer' => $cancellation->relationLoaded('customer') && $cancellation->customer !== null
                ? ['uuid' => $cancellation->customer->uuid, 'name' => $cancellation->customer->name]
                : null,
            'from_period' => $cancellation->from_period,
            'to_period' => $cancellation->to_period,
            'months_label' => self::rangeLabel($cancellation->from_period, $cancellation->to_period),
            // "Billed from" for a whole-bill cancellation: the month after the last one cancelled.
            'billed_from' => $cancellation->isFull() ? FreeMonthGrant::addMonths($cancellation->to_period, 1) : null,
            'full' => $cancellation->isFull(),
            'amount' => $cancellation->amount === null ? null : (string) $cancellation->amount,
            'total' => (string) $cancellation->total,
            'reason' => $cancellation->reason,
            'status' => $cancellation->status,
            'requested_by_name' => $cancellation->requestedBy?->name,
            'approved_by_name' => $cancellation->approvedBy?->name,
            'second_approved_by_name' => $cancellation->secondApprovedBy?->name,
            'rejected_by_name' => $cancellation->rejectedBy?->name,
            'rejection_reason' => $cancellation->rejection_reason,
            'created_at' => $cancellation->created_at?->toIso8601String(),
            'can_decide' => $viewer->can('approve', $cancellation),
        ];
    }

    /** "Dec 2026" or "Dec 2026 – Jan 2027". */
    public static function rangeLabel(string $from, string $to): string
    {
        return $from === $to ? self::monthLabel($from) : self::monthLabel($from).' – '.self::monthLabel($to);
    }

    public static function monthLabel(string $period): string
    {
        return Carbon::createFromFormat('!Y-m', $period)->format('M Y');
    }

    /** Above this total a second, final approval is needed (the arrears adjustments' threshold). */
    public static function threshold(): string
    {
        return bcadd((string) (Company::cached()?->arrears_second_approval_threshold ?? ArrearsAdjustment::DEFAULT_SECOND_APPROVAL_THRESHOLD), '0', 2);
    }

    private function requiresSecondApproval(BillCancellation $cancellation): bool
    {
        return bccomp((string) $cancellation->total, self::threshold(), 2) > 0;
    }

    /**
     * Writes the cancellation into every month already generated from its
     * first month on, then marks the bills already sent that changed.
     */
    private function apply(BillCancellation $cancellation): void
    {
        $customer = Customer::query()->findOrFail($cancellation->customer_id);

        $before = Manuscript::query()
            ->where('customer_id', $customer->id)
            ->where('period', '>=', $cancellation->from_period)
            ->get(['id', 'period', 'bill', 'total_bill'])
            ->keyBy('id');

        $this->grants->recalculateFrom($customer, $cancellation->from_period);
        // A run computed earlier must not publish its old figures over these.
        $customer->touch();

        Manuscript::query()
            ->whereIn('id', $before->keys())
            ->whereRaw("sent_log <> '[]'::jsonb")
            ->get()
            ->each(function (Manuscript $manuscript) use ($before): void {
                $old = $before->get($manuscript->id);
                $changed = bccomp((string) $old->bill, (string) $manuscript->bill, 2) !== 0
                    || bccomp((string) $old->total_bill, (string) $manuscript->total_bill, 2) !== 0;

                if ($changed) {
                    $manuscript->update(['needs_resend' => true]);
                }
            });
    }

    /** What the request takes off those months, at what they charge now. */
    private function totalFor(Customer $customer, string $from, string $to, ?string $amount): string
    {
        $plan = FreeMonthPlan::forCustomer($customer);
        $generated = Manuscript::query()->where('customer_id', $customer->id)->whereBetween('period', [$from, $to])->get()->keyBy('period');
        $total = '0.00';

        for ($period = $from; $period <= $to; $period = FreeMonthGrant::addMonths($period, 1)) {
            $charge = $this->chargeFor($customer, $period, $plan, $generated->get($period));
            $total = bcadd($total, $amount === null || bccomp($amount, $charge, 2) > 0 ? $charge : $amount, 2);
        }

        return $total;
    }

    /**
     * What $period charges before any cancellation: the generated bill when
     * there is one, else what the customer's services would charge.
     */
    private function chargeFor(Customer $customer, string $period, FreeMonthPlan $plan, ?Manuscript $manuscript): string
    {
        if ($manuscript !== null) {
            return bcadd((string) $manuscript->bill, (string) ($manuscript->cancelled_value ?? '0'), 2);
        }

        $fullBill = (string) $customer->bill;

        return bcadd($plan->charge($period, $fullBill), $plan->cancelledValue($period, $fullBill), 2);
    }
}
