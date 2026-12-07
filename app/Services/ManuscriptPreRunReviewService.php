<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Customer;
use App\Models\Manuscript;
use App\Models\Payment;
use App\Repositories\Contracts\CustomerRepositoryInterface;
use App\Support\Billing\FreeMonthPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The pre-run "who hasn't paid" review list (UX deliberation pass, this
 * cycle): a read-only, on-demand summary an admin can pull up BEFORE
 * clicking "Run Manuscript Calculation" for a period, surfacing which
 * currently-active customers are about to accrue a full period's arrears
 * with NOTHING covering it — no verified payment, no live prepaid window,
 * no leftover credit — so a data-entry gap (a payment that was recorded but
 * never verified, say) can be caught before the run locks a period's numbers
 * in, rather than discovered afterward.
 *
 * Deliberately NOT the same feature as, and does NOT share cached results
 * with, App\Services\CustomerEligibilityService's arrears-based
 * disconnection-eligibility board — that one asks "has this customer's
 * ACCUMULATED PRIOR arrears crossed 3x their bill" (a historical-balance
 * question, evaluated only past the payment deadline); this one asks "does
 * ANYTHING cover the UPCOMING period P specifically, right now" (a
 * forward-looking, always-available question). Both happen to be built on
 * App\Repositories\Contracts\CustomerRepositoryInterface::
 * activeWithLatestManuscript() since both need "every active customer plus
 * their latest manuscript", and both share the same "fully computed at
 * request time, not a persisted flag" reasoning (see that class's doc
 * comment for why) — but the filtering logic and the questions they answer
 * are unrelated. Do not conflate them or let one's result serve the other.
 *
 * Flags active customer C for period P when ALL of:
 *   1. customers.status = 'active'.
 *   2. No eligible verified payment for P — App\Models\Payment::
 *      scopeEligibleForPeriod(), the SAME predicate
 *      App\Support\ScheduledTasks\ManuscriptChunkDataResolver and
 *      App\Console\Commands\ManuscriptCalculate use to decide "eligible
 *      income for this period" when a real run actually executes. This is
 *      that scope's third caller, not a new, independently-drifting
 *      definition of "hasn't paid" (deliberately NOT `payments.created_at`
 *      falling in the current calendar month, which would disagree with
 *      what a real run actually consumes).
 *   3. NOT excluded by an active prepaid window — C's latest manuscript's
 *      `payment_expiration` is null or not in the future.
 *   4. NOT excluded by credit already covering the bill — C's latest
 *      manuscript's `credit` >= `customers.bill` (the CURRENT rate, not
 *      whatever `bill` the manuscript itself last recorded).
 *
 * A customer with no manuscript history at all yet (first-ever period) has
 * no prepaid window or credit to exclude them by definition, so rules 3/4
 * simply never apply — such a customer is flagged whenever rule 2 alone
 * flags them, which is the correct behavior: nothing yet covers their first
 * bill either.
 */
final class ManuscriptPreRunReviewService
{
    private const SCALE = 2;

    public function __construct(
        private readonly CustomerRepositoryInterface $customers,
    ) {}

    /**
     * @return array{summary: array{count: int, total_exposure: string}, customers: array<int, array<string, mixed>>}
     */
    public function reviewList(string $period, ?int $zoneId = null, ?Carbon $asOf = null): array
    {
        ['flagged' => $flagged, 'charges' => $charges, 'last_payment_dates' => $lastPaymentDateByCustomer] = $this->flagged($period, $zoneId, $asOf);

        return [
            'summary' => [
                'count' => $flagged->count(),
                'total_exposure' => $this->sumCharges($flagged, $charges),
            ],
            'customers' => $flagged
                ->map(fn (Customer $customer): array => $this->shape($customer, $lastPaymentDateByCustomer->get($customer->id), $charges[$customer->id]))
                ->values()
                ->all(),
        ];
    }

    /**
     * "Not paid yet" (owner, 2026-11-28): who has not paid the $billMonth
     * bill, live, without waiting for the next manuscript. It is exactly the
     * pre-run review for the FOLLOWING period — that run is the one that
     * consumes the money paid against $billMonth's bill — so the page and
     * the run can never disagree about who paid.
     *
     * The one addition: a customer whose payment is recorded but still
     * waiting for verification is not "unpaid" to the office, so those are
     * split out into their own list instead of being mixed in.
     *
     * @param  int|list<int>|null  $zoneIds
     * @return array{summary: array{unpaid_count: int, unpaid_total: string, pending_count: int, pending_total: string, owing_count: int, owing_total: string}, unpaid: list<array<string, mixed>>, pending: list<array<string, mixed>>, owing: list<array<string, mixed>>}
     */
    public function unpaidForBillMonth(string $billMonth, int|array|null $zoneIds = null): array
    {
        $nextPeriod = Carbon::createFromFormat('!Y-m', $billMonth)->addMonthNoOverflow()->format('Y-m');

        [
            'flagged' => $flagged, 'charges' => $charges, 'last_payment_dates' => $lastPaymentDates,
            'partly_paid' => $partlyPaid, 'paid' => $paid,
        ] = $this->flagged($nextPeriod, $zoneIds, null);

        $ids = [...$flagged->pluck('id')->all(), ...$partlyPaid->pluck('id')->all()];

        $pendingByCustomer = $ids === [] ? collect() : Payment::query()
            ->whereIn('customer_id', $ids)
            ->subscription()
            ->where('verification_status', 'pending')
            ->whereNull('processed_period')
            ->whereNull('reversed_at')
            ->selectRaw('customer_id, SUM(amount) as pending_amount')
            ->groupBy('customer_id')
            ->pluck('pending_amount', 'customer_id');

        // What the $billMonth bill asked for (bill + arrears - credit).
        $dueByCustomer = $ids === [] ? collect() : Manuscript::query()
            ->whereIn('customer_id', $ids)
            ->where('period', $billMonth)
            ->pluck('total_bill', 'customer_id');

        [$pending, $unpaid] = $flagged->partition(fn (Customer $customer): bool => $pendingByCustomer->has($customer->id));

        // What is still owed on the $billMonth bill: what it asked for less what was paid towards it.
        $owedBy = function (Customer $customer) use ($dueByCustomer, $paid, $charges): string {
            $due = $dueByCustomer->has($customer->id) ? $this->normalize((string) $dueByCustomer[$customer->id]) : $charges[$customer->id];
            $owed = bcsub($due, $paid->get($customer->id, '0.00'), self::SCALE);

            return bccomp($owed, '0', self::SCALE) > 0 ? $owed : '0.00';
        };

        // Paid part of the bill: still owing (owner, 2026-12-07) — a recorded,
        // unverified payment means the office has not checked the rest yet.
        $owing = $partlyPaid
            ->reject(fn (Customer $customer): bool => $pendingByCustomer->has($customer->id))
            ->filter(fn (Customer $customer): bool => $dueByCustomer->has($customer->id) && bccomp($owedBy($customer), '0', self::SCALE) > 0)
            ->values();

        $row = fn (Customer $customer): array => [
            ...$this->shape($customer, $lastPaymentDates->get($customer->id), $charges[$customer->id]),
            'account_code' => $customer->accountCode(),
            'amount_due' => $dueByCustomer->has($customer->id) ? $this->normalize((string) $dueByCustomer[$customer->id]) : null,
            'pending_amount' => $pendingByCustomer->has($customer->id) ? $this->normalize((string) $pendingByCustomer[$customer->id]) : null,
            'paid_amount' => $paid->get($customer->id),
            'owed' => $owedBy($customer),
        ];

        return [
            'summary' => [
                'unpaid_count' => $unpaid->count(),
                'unpaid_total' => $this->sumCharges($unpaid, $charges),
                'pending_count' => $pending->count(),
                'pending_total' => $pending->reduce(
                    fn (string $carry, Customer $customer): string => bcadd($carry, $this->normalize((string) $pendingByCustomer[$customer->id]), self::SCALE),
                    '0.00'
                ),
                'owing_count' => $owing->count(),
                'owing_total' => $owing->reduce(fn (string $carry, Customer $customer): string => bcadd($carry, $owedBy($customer), self::SCALE), '0.00'),
            ],
            'unpaid' => $unpaid->map($row)->values()->all(),
            'pending' => $pending->map($row)->values()->all(),
            'owing' => $owing->map($row)->values()->all(),
        ];
    }

    /**
     * The flagging itself (rules 1–5 in the class doc), shared by
     * reviewList() and unpaidForBillMonth().
     *
     * @param  int|list<int>|null  $zoneIds
     * @return array{flagged: Collection<int, Customer>, charges: Collection<int, string>, last_payment_dates: Collection<int, string>}
     */
    private function flagged(string $period, int|array|null $zoneIds, ?Carbon $asOf): array
    {
        // Same cutoff as ManuscriptCalculator::calculate(): prepaid coverage
        // is judged at the start of the period being billed, not today.
        $asOf ??= Carbon::createFromFormat('!Y-m', $period)->startOfMonth();

        $candidates = $this->customers->activeWithLatestManuscript($zoneIds);
        $customerIds = $candidates->pluck('id')->all();

        // customer id => what they have paid towards P (verified, not yet consumed by another month).
        $customerIdsWithEligiblePayment = Payment::query()
            ->whereIn('customer_id', $customerIds)
            ->eligibleForPeriod($period)
            ->groupBy('customer_id')
            ->selectRaw('customer_id, SUM(amount) as paid')
            ->pluck('paid', 'customer_id');

        $lastPaymentDateByCustomer = $this->lastPaymentDates($customerIds);

        // Rule 5 (installation phase 2): what period P actually charges —
        // the bill less its free services, nothing before the customer's
        // first billed month. A customer with nothing charged in P has
        // nothing to cover and is never flagged.
        $plans = FreeMonthPlan::forCustomers($candidates);
        $charges = $candidates->mapWithKeys(fn (Customer $customer): array => [
            $customer->id => ($plans[$customer->id] ?? FreeMonthPlan::none())->charge(
                $period,
                $this->normalize((string) $customer->bill),
                // Services still covered by months paid upfront (D15).
                collect((array) ($customer->latestManuscript?->service_prepaid ?? []))
                    ->filter(fn (array $row): bool => (int) ($row['months'] ?? 0) > 0)
                    ->keys()
                    ->map(fn (int|string $serviceId): int => (int) $serviceId)
                    ->values()
                    ->all(),
            ),
        ]);

        $flagged = $candidates
            ->reject(fn (Customer $customer): bool => bccomp($charges[$customer->id], '0', self::SCALE) <= 0)
            ->reject(fn (Customer $customer): bool => $customerIdsWithEligiblePayment->has($customer->id))
            ->reject(fn (Customer $customer): bool => $this->coveredByPrepaidWindow($customer, $asOf))
            ->reject(fn (Customer $customer): bool => $this->coveredByCredit($customer, $charges[$customer->id]))
            ->values();

        // Paid something towards P, but not all of it — "still owing"
        // (unpaidForBillMonth() compares it with what the bill asked for).
        $partlyPaid = $candidates
            ->filter(fn (Customer $customer): bool => $customerIdsWithEligiblePayment->has($customer->id))
            ->reject(fn (Customer $customer): bool => bccomp($charges[$customer->id], '0', self::SCALE) <= 0)
            ->reject(fn (Customer $customer): bool => $this->coveredByPrepaidWindow($customer, $asOf))
            ->values();

        return [
            'flagged' => $flagged,
            'charges' => $charges,
            'last_payment_dates' => $lastPaymentDateByCustomer,
            'partly_paid' => $partlyPaid,
            'paid' => $customerIdsWithEligiblePayment->map(fn ($paid): string => $this->normalize((string) $paid)),
        ];
    }

    /**
     * @param  Collection<int, Customer>  $customers
     * @param  Collection<int, string>  $charges
     */
    private function sumCharges(Collection $customers, Collection $charges): string
    {
        return $customers->reduce(
            fn (string $carry, Customer $customer): string => bcadd($carry, $charges[$customer->id], self::SCALE),
            '0.00'
        );
    }

    /**
     * Rule 3: excluded when the customer is inside a prepaid window — either
     * the draw-down counter (references/prepayment-drawdown.md:
     * prepaid_months_remaining > 0) OR the legacy calendar freeze
     * (payment_expiration set and still future as of $asOf). Null / elapsed
     * / zero on both excludes nobody.
     */
    private function coveredByPrepaidWindow(Customer $customer, Carbon $asOf): bool
    {
        $manuscript = $customer->latestManuscript;

        if ($manuscript === null) {
            return false;
        }

        if ((int) $manuscript->prepaid_months_remaining > 0) {
            return true;
        }

        $expiration = $manuscript->payment_expiration;

        return $expiration !== null && Carbon::parse($expiration)->greaterThan($asOf);
    }

    /**
     * Rule 4: credit >= what period P charges (customers.bill at the current
     * rate, less any free services) — bccomp, never
     * float, matching every other money comparison in this codebase
     * (ManuscriptCalculator, CustomerEligibilityService).
     */
    private function coveredByCredit(Customer $customer, string $charge): bool
    {
        $manuscript = $customer->latestManuscript;

        if ($manuscript === null) {
            return false;
        }

        $credit = $this->normalize((string) $manuscript->credit);
        $bill = $charge;

        return bccomp($credit, $bill, self::SCALE) >= 0;
    }

    /**
     * Batch-resolved once for every candidate (not per-customer) — same
     * "no N+1" discipline as App\Support\ScheduledTasks\ManuscriptChunkDataResolver.
     * Deliberately the most recent payment of ANY verification status
     * (mirrors CustomerController::lastPayment()'s existing
     * `latest('created_at')` convention) — purely informational context for
     * the reviewer ("when did this customer last pay anything"), not part of
     * the eligibility predicate above.
     *
     * @param  array<int, int>  $customerIds
     * @return Collection<int, string>
     */
    private function lastPaymentDates(array $customerIds): Collection
    {
        if ($customerIds === []) {
            return new Collection;
        }

        return Payment::query()
            ->whereIn('customer_id', $customerIds)
            ->subscription()
            ->selectRaw('customer_id, MAX(created_at) as last_payment_at')
            ->groupBy('customer_id')
            ->pluck('last_payment_at', 'customer_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(Customer $customer, ?string $lastPaymentAt, string $charge): array
    {
        return [
            'uuid' => $customer->uuid,
            'name' => $customer->name,
            'zone_uuid' => $customer->zone?->uuid,
            'zone_name' => $customer->zone?->name,
            'phone' => $customer->phone,
            'bill' => $charge,
            'last_payment_date' => $lastPaymentAt !== null ? Carbon::parse($lastPaymentAt)->toDateString() : null,
        ];
    }

    private function normalize(string $value): string
    {
        return bcadd($value, '0.00', self::SCALE);
    }
}
