<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\ManuscriptPreRunReviewService;
use App\Services\ZoneService;
use App\Support\BusinessTimezone;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/payments/unpaid — the phone's "Not paid yet" (owner,
 * 2026-11-28), the same list as the web page
 * (App\Http\Controllers\UnpaidCustomersController): who has not paid a
 * month's bill, live, before the next manuscript. Both lists come back
 * whole (a company is a few hundred customers); the phone searches them
 * itself. A role limited to its own zones gets only the zones it covers.
 */
class UnpaidCustomersController extends Controller
{
    public function __construct(
        private readonly ManuscriptPreRunReviewService $review,
        private readonly ZoneService $zones,
        private readonly TenantContext $context,
    ) {}

    public function index(Request $request): JsonResponse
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

        return response()->json([
            'month' => $month,
            'current_month' => $currentMonth,
            ...$this->review->unpaidForBillMonth($month, $picked ?? $this->context->zoneIds),
        ]);
    }
}
