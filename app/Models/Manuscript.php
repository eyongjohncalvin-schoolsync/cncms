<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BumpsCacheVersion;
use App\Models\Concerns\HasUuid;
use App\Models\Concerns\ScopesRouteBindingToBranch;
use App\Models\Scopes\BranchScope;
use App\Support\CacheVersion;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

#[Fillable(['customer_id', 'bill', 'total_arrears', 'credit', 'total_bill', 'payment_expiration', 'prepaid_months_remaining', 'prepaid_rate', 'free_value', 'service_prepaid', 'covered', 'covered_services', 'period', 'command_run_id', 'opening_balance_batch_id', 'sent_log', 'cancelled_value', 'needs_resend'])]
#[RouteKey('uuid')]
class Manuscript extends Model
{
    use Auditable, BelongsToBranch, BumpsCacheVersion, HasUuid, ScopesRouteBindingToBranch;

    /** @return list<string> */
    public function cacheVersions(): array
    {
        return [CacheVersion::MANUSCRIPTS];
    }

    /**
     * The bill's (invoice's) number — "{TENANT}-{YYYYMM}-{customer id}",
     * e.g. "SWECOM-202611-000042". Derived, never stored: the triple is
     * already unique per bill (one manuscript per customer per period). See
     * App\Services\ManuscriptService::billNumber()'s doc comment.
     */
    public static function billNumberFor(int $customerId, string $period): string
    {
        $tenantCode = strtoupper((string) (tenant()?->id ?? 'TEN'));

        return sprintf('%s-%s-%06d', $tenantCode, str_replace('-', '', $period), $customerId);
    }

    public function billNumber(): string
    {
        return self::billNumberFor($this->customer_id, $this->period);
    }

    protected function casts(): array
    {
        return [
            'bill' => 'decimal:2',
            'total_arrears' => 'decimal:2',
            'credit' => 'decimal:2',
            'total_bill' => 'decimal:2',
            'prepaid_months_remaining' => 'integer',
            'prepaid_rate' => 'decimal:2',
            'free_value' => 'decimal:2',
            'cancelled_value' => 'decimal:2',
            'needs_resend' => 'boolean',
            'service_prepaid' => 'array',
            'sent_log' => 'array',
            // `date:Y-m-d`, not bare `date`: the bare cast serializes to a
            // full ISO-8601 datetime ("2026-12-29T00:00:00.000000Z") in
            // Inertia props / API responses, which then renders raw in the
            // Manuscripts "Expiry" column and Customers/Show. The PHP-side
            // value is still a Carbon instance either way (ManuscriptCalculator,
            // CustomerStatusService, the PDF register's ->format('M y') are
            // unaffected) — only the JSON shape changes, to a plain date.
            'payment_expiration' => 'date:Y-m-d',
            'covered' => 'boolean',
            'covered_services' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScope(BranchScope::class);
    }

    /**
     * The single source of truth for the "covered through" / expiry label
     * shown in the manuscript register (both the PDF blade and
     * App\Exports\ManuscriptRegisterExport render this so the two exports can
     * never disagree). A post-paid customer carries an explicit
     * payment_expiration date; a prepaid customer carries only a month
     * counter (references/prepayment-drawdown.md), so derive the covered-
     * through month from this row's own period + prepaid_months_remaining.
     */
    public function expiryLabel(): string
    {
        // Free months (installation phase 2): a month where nothing was
        // charged because every service was free reads FREE — never
        // PREPAID, which is money the customer paid.
        if ($this->isFreeMonth()) {
            return 'FREE';
        }

        // The month's whole bill was cancelled (App\Models\BillCancellation).
        if ($this->isCancelledMonth()) {
            return 'CANCELLED';
        }

        if ($this->payment_expiration !== null) {
            return $this->payment_expiration->format('M y');
        }

        $prepaidMonths = (int) $this->prepaid_months_remaining;

        if ($prepaidMonths > 0) {
            // `!Y-m` pins the parse to the 1st of $period — without it,
            // createFromFormat keeps today's day-of-month and a run on the
            // 29th–31st shifts the base month forward before the add.
            return Carbon::createFromFormat('!Y-m', $this->period)
                ->addMonthsNoOverflow($prepaidMonths)
                ->format('M y');
        }

        return '-';
    }

    /**
     * Nothing charged this month because of free months (every service
     * free): free_value > 0 and the month's charge (`bill`) is 0.
     */
    public function isFreeMonth(): bool
    {
        return bccomp((string) ($this->free_value ?? '0'), '0', 2) > 0
            && bccomp((string) $this->bill, '0', 2) === 0;
    }

    /**
     * Part of this month's bill was cancelled (App\Models\BillCancellation):
     * the bill is shown as CORRECTED.
     */
    public function isCorrected(): bool
    {
        return bccomp((string) ($this->cancelled_value ?? '0'), '0', 2) > 0;
    }

    /** The month's whole bill was cancelled: something cancelled, nothing charged. */
    public function isCancelledMonth(): bool
    {
        return $this->isCorrected() && bccomp((string) $this->bill, '0', 2) === 0;
    }

    /**
     * The `command_runs` row (command='manuscript:calculate') that wrote or
     * last overwrote this row — nullable, see this column's migration doc
     * comment for why pre-migration historical rows are NULL here. Used by
     * the Delete/Rollback action's precise-scoping DELETE (see
     * SettingsCommandRunController::rollback()); never a display-only
     * relation today.
     */
    public function commandRun(): BelongsTo
    {
        return $this->belongsTo(CommandRun::class);
    }

    /** Its branch comes from its customer (BelongsToBranch). */
    protected function branchParent(): ?string
    {
        return 'customer';
    }

    /** Customer history: stays whole for its customer; fenced on lists and links instead (BelongsToBranch). */
    protected static function fencedByBranchScope(): bool
    {
        return false;
    }
}
