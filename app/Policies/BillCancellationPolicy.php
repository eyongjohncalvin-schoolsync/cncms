<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\BillCancellation;
use App\Models\User;
use App\Support\TenantContext;

/**
 * Cancelling a bill sent by mistake (owner, 2026-12-06) — the arrears
 * adjustments' two-stage maker-checker (App\Policies\ArrearsAdjustmentPolicy):
 *
 *  - create — `bills.cancel_request`.
 *  - first approval / rejection — `bills.cancel_approve`, never whoever asked.
 *  - second approval / rejection (above the threshold) —
 *    `bills.cancel_approve_final`, neither whoever asked nor whoever gave
 *    the first approval.
 *
 * The owner may act on their own requests at both stages, as for arrears
 * adjustments and free months.
 */
class BillCancellationPolicy
{
    public function __construct(
        private readonly TenantContext $context,
    ) {}

    /** The approvals list: anyone who asks for or decides cancellations. */
    public function viewAny(User $user): bool
    {
        return $this->context->can('bills.cancel_request')
            || $this->context->can('bills.cancel_approve')
            || $this->context->can('bills.cancel_approve_final');
    }

    public function create(User $user): bool
    {
        return $this->context->can('bills.cancel_request');
    }

    public function approve(User $user, BillCancellation $cancellation): bool
    {
        $owner = $this->context->isSuper();

        return match ($cancellation->status) {
            BillCancellation::STATUS_PENDING_APPROVAL => $this->context->can('bills.cancel_approve')
                && ($owner || $user->id !== $cancellation->requested_by),
            BillCancellation::STATUS_PENDING_SECOND_APPROVAL => $this->context->can('bills.cancel_approve_final')
                && ($owner || ($user->id !== $cancellation->requested_by && $user->id !== $cancellation->approved_by)),
            default => false,
        };
    }

    /** Whoever may approve at this stage may reject at it. */
    public function reject(User $user, BillCancellation $cancellation): bool
    {
        return $this->approve($user, $cancellation);
    }
}
