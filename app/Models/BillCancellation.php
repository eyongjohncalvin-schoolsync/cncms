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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer's bill cancelled because it went out by mistake (owner,
 * 2026-12-06) — e.g. the customer was told at connection their bill starts
 * in January, nobody told the office, and the December bill went out.
 *
 *  - `amount` null: the whole bill of every month from `from_period` to
 *    `to_period` is cancelled — "bill them from the month after to_period".
 *  - `amount` set: that much comes off the bill of one month
 *    (from_period = to_period).
 *
 * The billing engine reads approved ones statelessly, exactly like free
 * months (App\Support\Billing\FreeMonthPlan): the month's charge (`bill`,
 * which is also the collectors' target) is net of it, and the bill shows the
 * cancelled part (manuscripts.cancelled_value) as CORRECTED. A fully
 * cancelled month counts as covered, so the month after it is billed once
 * (not owed + billed), like the month after free months.
 *
 * Maker-checker like arrears adjustments: someone else approves; above
 * companies.arrears_second_approval_threshold a second, final approver too.
 * Only open months (the current month and later) — a closed month's bill
 * is corrected with an arrears adjustment. App\Services\BillCancellationService
 * is the only writer.
 *
 * @property ?string $amount
 * @property string $total
 */
#[Fillable([
    'customer_id', 'from_period', 'to_period', 'amount', 'total', 'reason', 'status', 'requested_by',
    'approved_by', 'approved_at', 'second_approved_by', 'second_approved_at', 'rejected_by', 'rejected_at', 'rejection_reason',
])]
#[RouteKey('uuid')]
class BillCancellation extends Model
{
    use Auditable, BelongsToBranch, BumpsCacheVersion, HasUuid, ScopesRouteBindingToBranch;

    public const string STATUS_PENDING_APPROVAL = 'pending_approval';

    public const string STATUS_PENDING_SECOND_APPROVAL = 'pending_second_approval';

    public const string STATUS_APPROVED = 'approved';

    public const string STATUS_REJECTED = 'rejected';

    /** @var list<string> */
    public const array OPEN_STATUSES = [self::STATUS_PENDING_APPROVAL, self::STATUS_PENDING_SECOND_APPROVAL];

    /** The longest run of months one request may cancel. */
    public const int MAX_MONTHS = 12;

    /** @return list<string> */
    public function cacheVersions(): array
    {
        return [CacheVersion::CUSTOMERS, CacheVersion::MANUSCRIPTS];
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'total' => 'decimal:2',
            'approved_at' => 'datetime',
            'second_approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScope(BranchScope::class);
    }

    // Cross-schema — User is pinned to the central connection.
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function secondApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'second_approved_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /**
     * @param  Builder<BillCancellation>  $query
     */
    public function scopeApproved(Builder $query): void
    {
        $query->where('status', self::STATUS_APPROVED);
    }

    /**
     * Asked or approved — the ones a new request must not overlap.
     *
     * @param  Builder<BillCancellation>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereIn('status', [...self::OPEN_STATUSES, self::STATUS_APPROVED]);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /** The whole bill (not part of it). */
    public function isFull(): bool
    {
        return $this->amount === null;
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
