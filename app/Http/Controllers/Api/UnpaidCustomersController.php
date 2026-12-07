<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Payment;
use App\Services\ManuscriptPreRunReviewService;
use App\Services\PaymentReminderService;
use App\Services\ZoneService;
use App\Support\BusinessTimezone;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/payments/unpaid — the phone's "Not paid yet" (owner,
 * 2026-11-28), the same list as the web page
 * (App\Http\Controllers\UnpaidCustomersController): who has not paid a
 * month's bill, live, before the next manuscript. The lists come back
 * whole (a company is a few hundred customers); the phone searches them
 * itself. A role limited to its own zones gets only the zones it covers.
 *
 * Payment reminders (owner, 2026-12-07): the unpaid and owing rows carry
 * the last reminder and, for the open month, the WhatsApp link; the phone
 * opens it and POSTs remind() to record it.
 */
class UnpaidCustomersController extends Controller
{
    public function __construct(
        private readonly ManuscriptPreRunReviewService $review,
        private readonly PaymentReminderService $reminders,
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

        $result = $this->review->unpaidForBillMonth($month, $picked ?? $this->context->zoneIds);
        $canRemind = $month === $currentMonth && $this->context->can('payments.send_reminder');

        return response()->json([
            'month' => $month,
            'current_month' => $currentMonth,
            'can_remind' => $canRemind,
            ...$result,
            'unpaid' => $this->reminders->annotate(collect($result['unpaid']), $month, $canRemind)->all(),
            'owing' => $this->reminders->annotate(collect($result['owing']), $month, $canRemind)->all(),
        ]);
    }

    /**
     * POST /api/v1/payments/unpaid/{customer}/remind — the reminder the phone
     * has just opened in WhatsApp, recorded.
     */
    public function remind(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('sendReminder', Payment::class);

        abort_unless($this->context->coversZone($customer->zone_id), 403);

        $message = $this->reminders->send($customer, $request->user(), $this->context->zoneIds);

        if ($message === null) {
            return response()->json(['message' => "{$customer->name} has nothing left to pay this month — no reminder sent."], 422);
        }

        return response()->json([
            'message' => "Reminder sent to {$customer->name}.",
            'reminded' => ['at' => $message->created_at->toIso8601String(), 'by' => $request->user()->name],
        ]);
    }
}
