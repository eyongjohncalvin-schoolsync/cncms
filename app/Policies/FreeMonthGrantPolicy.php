<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\FreeMonthGrant;
use App\Models\User;
use App\Services\FreeMonthGrantService;
use App\Services\ManuscriptRunLockService;
use App\Support\TenantContext;

/**
 * Free months (docs/plans/installation-and-promotions.md, phase 2).
 *
 *  - create (compensation, D12) — `compensation.request`.
 *  - approve / reject — `compensation.approve`, and never by whoever asked
 *    (maker ≠ checker, D8), the owner excepted exactly like arrears
 *    adjustments and installation waivers. Acts on the whole request
 *    (all rows sharing the grant's group_uuid).
 *  - cancel (months given by mistake, 2026-11-28) — `compensation.cancel`,
 *    while the request still has months from the current month on.
 */
class FreeMonthGrantPolicy
{
    public function __construct(
        private readonly TenantContext $context,
    ) {}

    public function create(User $user): bool
    {
        return $this->context->can('compensation.request');
    }

    public function approve(User $user, FreeMonthGrant $grant): bool
    {
        return $grant->status === FreeMonthGrant::STATUS_PENDING_APPROVAL
            && $this->context->can('compensation.approve')
            && ($user->id !== $grant->requested_by || $this->context->isSuper());
    }

    public function reject(User $user, FreeMonthGrant $grant): bool
    {
        return $this->approve($user, $grant);
    }

    /**
     * Cancel months already given (a mistake) — `compensation.cancel`, while
     * the request still has months left to take back.
     */
    public function cancel(User $user, FreeMonthGrant $grant): bool
    {
        return $this->context->can('compensation.cancel')
            && FreeMonthGrantService::isCancellable($grant, app(ManuscriptRunLockService::class)->currentPeriod());
    }
}
