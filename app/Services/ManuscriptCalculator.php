<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ArrearsAdjustment;
use App\Models\Customer;
use App\Models\Manuscript;
use App\Models\Payment;
use App\Support\Billing\FreeMonthPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The monthly manuscript billing engine.
 *
 * Computes, for a single customer and a single 'YYYY-MM' period, the arrears,
 * credit, and total_bill that `manuscript:calculate` should write to the
 * `manuscripts` table — without touching the database itself. The caller
 * (currently the manuscript:calculate console command) is responsible for
 * persisting the returned ManuscriptCalculationResult and for stamping
 * `processed_at`/`processed_period` on the payments/adjustments it says were
 * consumed.
 *
 * Ledger model
 * ------------
 * Only `verification_status = 'verified'` payments the caller has determined
 * are ELIGIBLE for this period are treated as income — pending and rejected
 * payments never affect billing (business-rules.md #2, #9). Eligibility
 * itself is the caller's concern (see the $eligibleVerifiedPayments param
 * below and App\Support\ScheduledTasks\ManuscriptChunkDataResolver /
 * App\Console\Commands\ManuscriptCalculate, which both resolve it the same
 * way): a payment is eligible for period P when it has never yet been
 * consumed by any period's calculation (`processed_period IS NULL` — this is
 * what lets a frozen customer's payment carry forward untouched across
 * however many disconnected/passive/prepaid periods pass before it's finally
 * consumed) OR it was already consumed by this SAME period P
 * (`processed_period = P`), which is what makes re-running P idempotent —
 * a second run for the same period sees the identical payment set as the
 * first, not zero. `processed_period` is stamped, alongside the existing
 * `processed_at` timestamp, once a payment is actually consumed (see
 * ManuscriptCalculationResult's doc comment) — this replaced a plain
 * `processed_at IS NULL` boolean check, which could not distinguish "never
 * consumed" from "already consumed by this exact period," and silently
 * fabricated a full period's worth of phantom arrears on any re-run.
 *
 * $eligibleAdjustments (the Arrears Adjustment feature) uses the IDENTICAL
 * idempotency mechanism, applied to App\Models\ArrearsAdjustment instead of
 * Payment: eligible for period P when `status = 'approved' AND target_period
 * = P AND (processed_period IS NULL OR processed_period = P)` — resolved by
 * the caller (see App\Support\ScheduledTasks\ManuscriptChunkDataResolver and
 * App\Console\Commands\ManuscriptCalculate, which both resolve it the same
 * way, exactly like $eligibleVerifiedPayments). Unlike payments, an eligible
 * adjustment is consumed in EVERY branch below, including the frozen ones —
 * see "Special cases" below.
 *
 * Each period carries forward a single net figure from the previous period:
 *
 *     previousNet = previousManuscript.total_arrears - previousManuscript.credit
 *
 * (or, for a customer's very first manuscript ever, previousNet = customers.others
 * — the imported seed balance, applied exactly once per business-rules.md #8).
 *
 *     net = previousNet + (bill - income) ± adjustmentTotal
 *
 * where adjustmentTotal is the signed sum of this period's eligible
 * adjustments — a 'decrease' adjustment subtracts from net (reduces what the
 * customer owes), an 'increase' adjustment adds to it. A positive net is
 * arrears (still owed); a negative net becomes credit. This is what makes
 * credit "consumed before arrears": leftover credit from an overpayment
 * reduces `previousNet` below zero, which directly offsets next period's
 * bill before any new arrears can accrue. total_bill is then
 * `bill + total_arrears - credit`, clamped to a minimum of 0, matching the
 * core formula in database-schema.md.
 *
 * Special cases (business-rules.md #6, #7, #8):
 * - `disconnected`, `passive`, and `suspended` customers accrue no NEW
 *   charge (no bill, no income) — but an approved arrears adjustment still
 *   applies: `net = previousNet ± adjustmentTotal`, split into
 *   totalArrears/credit the same way as any other period, with total_bill
 *   still forced to 0 (freezing means no CHARGE is due while frozen, not
 *   that a correction can't land). This is the Arrears Adjustment feature's
 *   central use case — a disconnected customer's stale, wrong arrears figure
 *   is real and must be fixable without first reconnecting them. No payments
 *   are consumed here (so a reconnection payment recorded while still
 *   disconnected/suspended is picked up cleanly by the next normal run
 *   instead of being silently absorbed while frozen) — but eligible
 *   adjustments ARE consumed here, every time, since there is no later
 *   "unfrozen" run that would otherwise ever pick them up for a customer who
 *   stays frozen indefinitely. `suspended` was added alongside
 *   `disconnected` because payments are already blocked for both statuses
 *   (StorePaymentRequest, PaymentService::createMany(), SyncService) — a
 *   suspended customer had no way to pay down arrears that kept accruing
 *   every period, which could balloon into a large, effectively unpayable
 *   debt over a long suspension. See CustomerStatusService::reconnectOne()'s
 *   doc comment for the reconnection FINE, which is a separate, admin-
 *   discretion opt-in concern (2026-08 owner decision) uniformly for either
 *   status — nothing about it varies between `disconnected` and `suspended`
 *   any more, unlike the arrears-freezing behavior above.
 * - A customer with a `months`/`yearly` frequency payment sets/extends
 *   `payment_expiration`. While that date is still in the future, billing is
 *   frozen the same way (no new bill/income applied) — the prepayment's
 *   value is "spent" via the expiration mechanism, not the arrears/credit
 *   ledger — but, exactly like the disconnected/passive/suspended branch
 *   above, an eligible arrears adjustment still applies and is still
 *   consumed. Only the payment(s) that established the expiration are
 *   marked processed; normal monthly billing resumes automatically once
 *   `payment_expiration` is no longer in the future.
 */
/*
 * Free months & first billed month (docs/plans/installation-and-promotions.md,
 * phase 2) — every branch above reads App\Support\Billing\FreeMonthPlan:
 *  - before customers.billing_starts_period nothing is charged (frozen,
 *    reason 'not_started'; payments wait);
 *  - a month's charge is the bill less the services free that month (D7);
 *    a fully free month uses no prepaid month (D6) and, for a legacy
 *    prepaid window, pushes payment_expiration back a month;
 *  - free months run by calendar on the grants, so frozen months still use
 *    them (D5); their value is reported in free_value, never in the ledger;
 *  - months paid upfront per service (D15, payments.service_months) are
 *    counters carried on manuscripts.service_prepaid: a month the service
 *    is free or the customer is frozen uses none, so N paid months cover N
 *    billed months of that service;
 *  - once free and paid months end, every customer is billed on the same
 *    ledger and pay-ahead rule (D18) — there is no separate rule for new
 *    customers. billing_starts_period is only the installation month:
 *    nothing is billed before it.
 *
 * Bill cancellations (owner, 2026-12-06, App\Models\BillCancellation) are
 * read from the same plan: the month's charge is net of them (so `bill`,
 * the collectors' target, drops), cancelled_value records what came off,
 * and a month whose whole bill was cancelled is covered (reason
 * 'cancelled'): it uses no prepaid month and the next month is billed once.
 */
final class ManuscriptCalculator
{
    private const SCALE = 2;

    /**
     * @param  ?Manuscript  $previousManuscript  The customer's most recent manuscript row with
     *                                           `period` < $period (or null if this is their first
     *                                           manuscript ever), resolved by the caller — see
     *                                           App\Console\Commands\ManuscriptCalculate, which
     *                                           batch-resolves this per chunk instead of one query
     *                                           per customer.
     * @param  Collection<int, Payment>  $eligibleVerifiedPayments  This customer's
     *                                                              `verification_status = 'verified'` payments eligible
     *                                                              for period $period — see this class's doc comment for
     *                                                              exactly what "eligible" means and why — resolved by
     *                                                              the caller the same way.
     * @param  Collection<int, ArrearsAdjustment>  $eligibleAdjustments  This customer's `status =
     *                                                                   'approved'` arrears adjustments eligible for period
     *                                                                   $period — see this class's doc comment for exactly
     *                                                                   what "eligible" means, resolved by the caller the
     *                                                                   same way as $eligibleVerifiedPayments.
     * @param  ?FreeMonthPlan  $freeMonths  The customer's free months, per-service prices and
     *                                      installation month (App\Support\Billing\FreeMonthPlan),
     *                                      batch-resolved by the run per chunk; loaded here when a
     *                                      caller passes null.
     */
    public function calculate(
        Customer $customer,
        string $period,
        ?Manuscript $previousManuscript,
        Collection $eligibleVerifiedPayments,
        Collection $eligibleAdjustments,
        ?Carbon $asOf = null,
        ?FreeMonthPlan $freeMonths = null,
    ): ManuscriptCalculationResult {
        // Prepaid coverage is judged by MONTH against the billed period, never
        // the day the run executes: runs happen late in month N-1, so a "now"
        // cutoff once treated an expiry that lapses before month N (28 Sep,
        // run on 22 Sep for October) as covering month N (owner, 2026-09-22).
        // Since 2026-10-26 only the expiry's month counts (see below); $asOf
        // is kept for callers' signatures but no longer decides coverage.
        unset($asOf);
        $freeMonths ??= FreeMonthPlan::forCustomer($customer);

        $fullBill = $this->normalize((string) $customer->bill);
        $hasPlan = ! $freeMonths->isEmpty();

        $isFirstRun = $previousManuscript === null;

        $previousArrears = $isFirstRun
            ? $this->normalize((string) $customer->others)
            : $this->normalize((string) $previousManuscript->total_arrears);

        $previousCredit = $isFirstRun
            ? '0.00'
            : $this->normalize((string) $previousManuscript->credit);

        $previousExpiration = $isFirstRun ? null : $previousManuscript->payment_expiration;

        // Draw-down prepayment state carried forward from the prior row
        // (references/prepayment-drawdown.md). 0 / null for everyone not in a
        // months/yearly prepaid window.
        $previousPrepaidMonths = $isFirstRun ? 0 : (int) $previousManuscript->prepaid_months_remaining;
        $previousPrepaidRate = $isFirstRun || $previousManuscript->prepaid_rate === null
            ? null
            : $this->normalize((string) $previousManuscript->prepaid_rate);

        // Months paid upfront PER SERVICE (installation phase 2 revision,
        // D15) — service id => [months, rate], carried forward like the
        // whole-bill counter above.
        $previousServicePrepaid = $isFirstRun ? [] : $this->servicePrepaidFrom($previousManuscript->service_prepaid);

        $adjustmentNet = $this->adjustmentNet($eligibleAdjustments);
        $processedAdjustments = $eligibleAdjustments->values();

        // Owner, 2026-10-26: covered months — free, paid ahead, or an
        // old-system date — are paid. The first month after them is billed
        // normally: that month's bill once, nothing owed (never "owed + the
        // bill on top"). From the next month the customer is like everyone.
        // A month whose whole bill was cancelled counts as covered too
        // (owner, 2026-12-06): a customer told "your bill starts in
        // January" gets January's bill once, as after free months.
        // A new customer's first billed month is billed once too (owner,
        // 2026-12-07, replacing D18): nothing was owed before it, so a
        // payment for it pays that month — never "owed + the bill on top".
        $newCustomer = $freeMonths->billingStartsPeriod !== null
            && $freeMonths->billingStartsPeriod !== FreeMonthPlan::NOT_ACTIVATED;
        $justUncovered = $isFirstRun ? $newCustomer : (
            (bool) $previousManuscript->covered
            || ($hasPlan && $freeMonths->isFullyFree((string) $previousManuscript->period, $fullBill))
            || ($hasPlan && $freeMonths->isFullyCancelled((string) $previousManuscript->period, $fullBill))
            || ($newCustomer && $freeMonths->beforeBillingStarts((string) $previousManuscript->period))
        );

        // Before the installation month nothing is billed at all — like a
        // frozen month, payments wait for the first real run.
        $notStarted = $freeMonths->beforeBillingStarts($period);

        // A VIP without "Bill this VIP" ticked is frozen the same way
        // (owner, 2026-11-01).
        $notBilled = $customer->isExcludedFromBilling();

        if ($notStarted || $notBilled || in_array($customer->status, ['disconnected', 'passive', 'suspended'], true)) {
            [$totalArrears, $credit] = $this->splitNet($this->add($this->sub($previousArrears, $previousCredit), $adjustmentNet));

            return new ManuscriptCalculationResult(
                bill: $hasPlan ? $freeMonths->charge($period, $fullBill) : $fullBill,
                totalArrears: $totalArrears,
                credit: $credit,
                totalBill: '0.00',
                paymentExpiration: $previousExpiration ? Carbon::parse($previousExpiration) : null,
                income: '0.00',
                adjustmentNet: $adjustmentNet,
                isFirstRun: $isFirstRun,
                isFrozen: true,
                frozenReason: $notStarted ? 'not_started' : ($notBilled ? 'not_billed' : $customer->status),
                processedPayments: new Collection,
                processedAdjustments: $processedAdjustments,
                // PD-8: a frozen customer does NOT consume prepaid months —
                // carry the window forward untouched so it is all still there
                // on reconnection (per service too). Free months, by
                // contrast, keep running by calendar (D5) — they live on the
                // grants, not here.
                prepaidMonthsRemaining: $previousPrepaidMonths,
                prepaidRate: $previousPrepaidRate,
                servicePrepaid: $previousServicePrepaid,
                cancelledValue: $hasPlan ? $freeMonths->cancelledValue($period, $fullBill) : '0.00',
            );
        }

        $freeValue = $hasPlan ? $freeMonths->freeValue($period, $fullBill) : '0.00';
        $fullyFree = $hasPlan && $freeMonths->isFullyFree($period, $fullBill);
        // The month's whole bill was cancelled (App\Models\BillCancellation).
        $fullyCancelled = $hasPlan && $freeMonths->isFullyCancelled($period, $fullBill);

        $expiringPayments = $eligibleVerifiedPayments
            ->filter(fn (Payment $payment): bool => $payment->expiration_date !== null);

        $candidateExpiration = $expiringPayments
            ->map(fn (Payment $payment): Carbon => Carbon::parse($payment->expiration_date))
            ->when($previousExpiration, fn (Collection $dates) => $dates->push(Carbon::parse($previousExpiration)))
            ->max();

        // Only the month counts (owner, 2026-10-26): an old-system expiry
        // anywhere in a month — the 1st or the 29th — covers that month, and
        // the customer is billed from the next one. Days never matter.
        if ($candidateExpiration !== null && $candidateExpiration->format('Y-m') >= $period) {
            [$totalArrears, $credit] = $this->splitNet($this->add($this->sub($previousArrears, $previousCredit), $adjustmentNet));

            // D6 (free first, then paid months): a month that is entirely
            // free — or whose bill was cancelled — does not use up a legacy
            // prepaid window: push its end back one month so the customer
            // keeps every month they paid for.
            $paymentExpiration = $fullyFree || $fullyCancelled ? $candidateExpiration->copy()->addMonthNoOverflow() : $candidateExpiration;

            return new ManuscriptCalculationResult(
                bill: $hasPlan ? $freeMonths->charge($period, $fullBill) : $fullBill,
                totalArrears: $totalArrears,
                credit: $credit,
                totalBill: '0.00',
                paymentExpiration: $paymentExpiration,
                income: '0.00',
                adjustmentNet: $adjustmentNet,
                isFirstRun: $isFirstRun,
                isFrozen: true,
                frozenReason: 'prepaid',
                processedPayments: $expiringPayments->values(),
                processedAdjustments: $processedAdjustments,
                // A legacy (pre-cutover) prepaid customer could in principle
                // also carry a draw-down window from a later payment — pass
                // it through untouched, same as the status-freeze branch.
                prepaidMonthsRemaining: $previousPrepaidMonths,
                prepaidRate: $previousPrepaidRate,
                freeValue: $freeValue,
                servicePrepaid: $previousServicePrepaid,
                cancelledValue: $hasPlan ? $freeMonths->cancelledValue($period, $fullBill) : '0.00',
            );
        }

        // --- Months paid upfront per service (D15) ---
        // A "paid upfront" payment (payments.service_months) adds months to
        // each service's own counter at that service's locked price. This
        // month, every service that is not free and still has months left
        // is covered and uses one; the rest of the bill is charged as usual.
        $servicePayments = $eligibleVerifiedPayments->filter(fn (Payment $payment): bool => ! empty($payment->service_months));
        $servicePrepaid = $previousServicePrepaid;
        $serviceLeftover = '0.00';

        foreach ($servicePayments as $payment) {
            $cost = '0.00';

            foreach ((array) $payment->service_months as $row) {
                $serviceId = (int) ($row['service_id'] ?? 0);
                $months = (int) ($row['months'] ?? 0);
                $rate = $this->normalize((string) ($row['rate'] ?? '0'));

                if ($serviceId <= 0 || $months <= 0) {
                    continue;
                }

                $servicePrepaid[$serviceId] = [
                    'months' => ($servicePrepaid[$serviceId]['months'] ?? 0) + $months,
                    'rate' => $rate,
                ];
                $cost = $this->add($cost, $this->mul((string) $months, $rate));
            }

            // Anything the months didn't use is ordinary money (credit).
            $serviceLeftover = $this->add($serviceLeftover, $this->sub($this->normalize((string) $payment->amount), $cost));
        }

        $coveredServiceIds = [];

        // A month whose whole bill was cancelled uses no month paid upfront.
        $wholeBillCancelled = $hasPlan && $freeMonths->hasFullCancellation($period);

        foreach ($servicePrepaid as $serviceId => $state) {
            if (! $wholeBillCancelled && $state['months'] > 0 && isset($freeMonths->servicePrices[$serviceId]) && ! $freeMonths->isServiceFree($serviceId, $period)) {
                $coveredServiceIds[] = $serviceId;
                $servicePrepaid[$serviceId]['months']--;
            }
        }

        $billDue = $hasPlan || $coveredServiceIds !== [] ? $freeMonths->charge($period, $fullBill, $coveredServiceIds) : $fullBill;
        $cancelledValue = $hasPlan ? $freeMonths->cancelledValue($period, $fullBill, $coveredServiceIds) : '0.00';
        $fullyCancelled = $hasPlan && $freeMonths->isFullyCancelled($period, $fullBill, $coveredServiceIds);
        $nothingCharged = $this->compare($billDue, '0.00') === 0 && ($fullyFree || $coveredServiceIds !== [] || $fullyCancelled);
        $chargedReason = match (true) {
            ! $nothingCharged => null,
            $fullyFree && $coveredServiceIds === [] => 'free',
            $fullyCancelled && $coveredServiceIds === [] => 'cancelled',
            default => 'prepaid',
        };

        // What this month adds to what is owed. Normally the whole charge
        // (pay-ahead rule: owed now, and the bill shows it again on top). But
        // a month — or a service — coming straight out of covered months
        // (free, or paid ahead) is billed once, as the bill, not owed too
        // (owner, 2026-10-26). Whole bill: $justUncovered. One service: free
        // last month by calendar, or paid ahead on its own last month.
        $chargeEntering = $justUncovered ? '0.00' : $billDue;

        if (! $justUncovered && ! $isFirstRun && $freeMonths->servicePrices !== []) {
            $previousPeriod = (string) $previousManuscript->period;
            $previousCoveredServices = array_map('intval', (array) ($previousManuscript->covered_services ?? []));

            foreach ($freeMonths->servicePrices as $serviceId => $price) {
                $chargedNow = ! $freeMonths->isServiceFree((int) $serviceId, $period) && ! in_array((int) $serviceId, $coveredServiceIds, true);
                $coveredBefore = $freeMonths->isServiceFree((int) $serviceId, $previousPeriod) || in_array((int) $serviceId, $previousCoveredServices, true);

                if ($chargedNow && $coveredBefore) {
                    $chargeEntering = $this->sub($chargeEntering, $this->normalize((string) $price));
                }
            }

            if ($this->compare($chargeEntering, '0.00') < 0) {
                $chargeEntering = '0.00';
            }
        }

        // --- Draw-down prepayment branch (references/prepayment-drawdown.md) ---
        // A months/yearly payment with NO expiration_date (and no per-service
        // months) is a whole-bill draw-down prepayment: it buys N whole billing
        // periods at the rate in effect when it was made, and the account carries a
        // prepaid_months_remaining counter. A covered period is not charged
        // the monthly bill at all (so a later rate change is irrelevant —
        // PD-3); total_bill shows only outstanding old debt.
        $drawdownPayments = $eligibleVerifiedPayments->filter(
            fn (Payment $payment): bool => in_array($payment->frequency, ['months', 'yearly'], true)
                && $payment->expiration_date === null
                && empty($payment->service_months),
        );

        if ($previousPrepaidMonths > 0 || $drawdownPayments->isNotEmpty()) {
            $arrears = $previousArrears;
            $credit = $this->add($previousCredit, $serviceLeftover);
            $prepaidMonths = $previousPrepaidMonths;
            $prepaidRate = $previousPrepaidRate;

            // 1. Owner's rule: debt is cleared before anything is prepaid. Any
            //    ordinary payment this period pays the debt first (a customer
            //    who paid their debt, then bought an offer the same month,
            //    gets the whole offer); what it doesn't need is credit.
            $otherIncome = $eligibleVerifiedPayments
                ->reject(fn (Payment $payment): bool => $drawdownPayments->contains($payment) || $servicePayments->contains($payment))
                ->reduce(
                    fn (string $carry, Payment $payment): string => $this->add($carry, $this->normalize((string) $payment->amount)),
                    '0.00',
                );
            $paidDown = $this->compare($arrears, '0.00') <= 0 ? '0.00' : ($this->compare($otherIncome, $arrears) < 0 ? $otherIncome : $arrears);
            $arrears = $this->sub($arrears, $paidDown);
            $credit = $this->add($credit, $this->sub($otherIncome, $paidDown));

            // 2. Each prepayment then clears whatever debt is left, and only
            //    the rest buys months — up to the months the customer paid
            //    for (the office checks those when it verifies); anything
            //    over is credit.
            foreach ($drawdownPayments as $payment) {
                $amount = $this->normalize((string) $payment->amount);
                $rate = $this->normalize((string) ($payment->prepaid_rate ?? $customer->bill));
                $intendedMonths = $payment->frequency === 'yearly' ? 12 : (int) ($payment->months ?? 0);

                $outstanding = $this->compare($arrears, $credit) > 0 ? $this->sub($arrears, $credit) : '0.00';
                $cleared = $this->compare($amount, $outstanding) < 0 ? $amount : $outstanding;
                $arrears = $this->sub($arrears, $cleared);
                if ($this->compare($arrears, '0.00') < 0) {
                    $arrears = '0.00';
                }
                $spendable = $this->sub($amount, $cleared);
                $cap = $intendedMonths > 0 ? $intendedMonths : PHP_INT_MAX;

                $offerPrice = $this->normalize((string) ($payment->offer_price ?? $payment->amount));

                if ($payment->prepayment_offer_id !== null && (int) $payment->months > 0 && $this->compare($spendable, $offerPrice) >= 0) {
                    // A prepayment offer ("4 months for 10,000") buys exactly
                    // its months for exactly its price — never divided by a
                    // rate, so 5,000 for 3 months is 3 months, no cents left.
                    // Any old debt in the payment was cleared just above; if
                    // what is left can't cover the offer (the debt was bigger
                    // than the collector saw), it falls through to an ordinary
                    // prepayment below — the office already holds such a payment.
                    $monthsBought = (int) $payment->months;
                    $cost = $offerPrice;
                } elseif ($hasPlan) {
                    // D7: the advance covers exactly what is charged each
                    // month — fully free months are skipped, a partly free
                    // month costs only its charged part.
                    $bought = $freeMonths->monthsBought($period, $spendable, $rate, $cap, $prepaidMonths, $fullBill);
                    $monthsBought = $bought['months'];
                    $cost = $bought['cost'];
                } else {
                    $monthsBought = min($cap, $this->wholeMonths($spendable, $rate));
                    $cost = $this->mul((string) $monthsBought, $rate);
                }

                $prepaidMonths += $monthsBought;
                // Anything the whole months didn't consume is loose credit,
                // drawn at the current rate once the window ends (Q3).
                $credit = $this->add($credit, $this->sub($spendable, $cost));
                if ($this->compare($rate, '0.00') > 0) {
                    $prepaidRate = $rate;
                }
            }

            // 3. Net position (the ordinary income was already netted in step 1) WITHOUT this period's monthly charge when a
            //    prepaid month covers it; WITH it when the window is already
            //    empty (a new prepayment too small to buy a whole month). A
            //    month with nothing charged (free, or covered per service)
            //    uses no whole-bill month: free first, then paid (D6).
            $coveredThisPeriod = $prepaidMonths > 0 && (! ($hasPlan || $coveredServiceIds !== []) || $this->compare($billDue, '0.00') > 0);
            // Just out of covered months (whole bill or a service): billed once, as the bill (not owed too).
            $chargeThisPeriod = $coveredThisPeriod ? '0.00' : $chargeEntering;

            $net = $this->add(
                $this->add($this->sub($arrears, $credit), $chargeThisPeriod),
                $adjustmentNet,
            );
            [$totalArrears, $creditOut] = $this->splitNet($net);

            if ($coveredThisPeriod) {
                $prepaidMonths -= 1;
            }
            if ($prepaidMonths <= 0) {
                $prepaidRate = null;
            }

            // Covered period: total_bill is outstanding debt only, no buffer
            // (they are prepaid). Uncovered edge: fall back to the normal
            // formula (bill + arrears - credit).
            $totalBill = $coveredThisPeriod
                ? $totalArrears
                : $this->add($billDue, $this->sub($totalArrears, $creditOut));
            if ($this->compare($totalBill, '0.00') < 0) {
                $totalBill = '0.00';
            }

            return new ManuscriptCalculationResult(
                bill: $billDue,
                totalArrears: $totalArrears,
                credit: $creditOut,
                totalBill: $totalBill,
                // Draw-down never writes payment_expiration — that field is
                // the LEGACY freeze branch's carry-forward and re-triggers it
                // on the next period if set. The "covered through" date is
                // derived for display from prepaid_months_remaining instead
                // (register PDF, API, pre-run review).
                paymentExpiration: null,
                income: $otherIncome,
                adjustmentNet: $adjustmentNet,
                isFirstRun: $isFirstRun,
                isFrozen: $coveredThisPeriod || $nothingCharged,
                frozenReason: $coveredThisPeriod ? 'prepaid' : $chargedReason,
                processedPayments: $eligibleVerifiedPayments->values(),
                processedAdjustments: $processedAdjustments,
                prepaidMonthsRemaining: max(0, $prepaidMonths),
                prepaidRate: $prepaidRate,
                freeValue: $freeValue,
                servicePrepaid: $servicePrepaid,
                coveredServiceIds: $coveredServiceIds,
                cancelledValue: $cancelledValue,
            );
        }

        $income = $eligibleVerifiedPayments
            ->reject(fn (Payment $payment): bool => $servicePayments->contains($payment))
            ->reduce(
                fn (string $carry, Payment $payment): string => $this->add($carry, $this->normalize((string) $payment->amount)),
                $serviceLeftover,
            );

        // Same ledger for everyone (D18): this month's charge (the bill less
        // free services and services paid upfront) enters net, and the bill
        // shows it once more on top — the pay-ahead rule (step 5).
        $net = $this->add(
            // Just out of covered months (whole bill or a service): billed once, as the bill — not owed too.
            $this->add($this->sub($previousArrears, $previousCredit), $this->sub($chargeEntering, $income)),
            $adjustmentNet,
        );

        [$totalArrears, $credit] = $this->splitNet($net);

        $totalBill = $this->add($billDue, $this->sub($totalArrears, $credit));

        if ($this->compare($totalBill, '0.00') < 0) {
            $totalBill = '0.00';
        }

        return new ManuscriptCalculationResult(
            bill: $billDue,
            totalArrears: $totalArrears,
            credit: $credit,
            totalBill: $totalBill,
            paymentExpiration: null,
            income: $income,
            adjustmentNet: $adjustmentNet,
            isFirstRun: $isFirstRun,
            isFrozen: $nothingCharged,
            frozenReason: $chargedReason,
            processedPayments: $eligibleVerifiedPayments->values(),
            processedAdjustments: $processedAdjustments,
            freeValue: $freeValue,
            servicePrepaid: $servicePrepaid,
            coveredServiceIds: $coveredServiceIds,
            cancelledValue: $cancelledValue,
        );
    }

    /**
     * manuscripts.service_prepaid as service id => [months, rate].
     *
     * @return array<int, array{months: int, rate: string}>
     */
    private function servicePrepaidFrom(mixed $stored): array
    {
        $state = [];

        foreach ((array) $stored as $serviceId => $row) {
            $months = (int) ($row['months'] ?? 0);

            if ($months > 0) {
                $state[(int) $serviceId] = ['months' => $months, 'rate' => $this->normalize((string) ($row['rate'] ?? '0'))];
            }
        }

        return $state;
    }

    /**
     * Signed sum of this period's eligible adjustments: 'decrease' amounts
     * subtract, 'increase' amounts add — see this class's doc comment for
     * the ± adjustmentTotal formula.
     *
     * @param  Collection<int, ArrearsAdjustment>  $eligibleAdjustments
     */
    private function adjustmentNet(Collection $eligibleAdjustments): string
    {
        return $eligibleAdjustments->reduce(
            function (string $carry, ArrearsAdjustment $adjustment): string {
                $amount = $this->normalize((string) $adjustment->amount);

                return $adjustment->direction === 'increase'
                    ? $this->add($carry, $amount)
                    : $this->sub($carry, $amount);
            },
            '0.00'
        );
    }

    /**
     * Splits a net ledger figure into (totalArrears, credit): a positive net
     * is still-owed arrears; a negative (or zero) net becomes credit —
     * shared by every branch above so the split logic can never drift
     * between the frozen and non-frozen paths.
     *
     * @return array{0: string, 1: string}
     */
    private function splitNet(string $net): array
    {
        if ($this->compare($net, '0.00') > 0) {
            return [$net, '0.00'];
        }

        return ['0.00', $this->negate($net)];
    }

    private function normalize(string $value): string
    {
        return bcadd($value, '0.00', self::SCALE);
    }

    private function add(string $a, string $b): string
    {
        return bcadd($a, $b, self::SCALE);
    }

    private function sub(string $a, string $b): string
    {
        return bcsub($a, $b, self::SCALE);
    }

    private function negate(string $a): string
    {
        return bcsub('0.00', $a, self::SCALE);
    }

    private function compare(string $a, string $b): int
    {
        return bccomp($a, $b, self::SCALE);
    }

    private function mul(string $a, string $b): string
    {
        return bcmul($a, $b, self::SCALE);
    }

    /**
     * How many whole billing periods `$amount` buys at `$rate`
     * (references/prepayment-drawdown.md — draw-down months are whole, no
     * proration). A non-positive rate buys nothing.
     */
    private function wholeMonths(string $amount, string $rate): int
    {
        if ($this->compare($rate, '0.00') <= 0 || $this->compare($amount, $rate) < 0) {
            return 0;
        }

        return (int) bcdiv($amount, $rate, 0);
    }
}
