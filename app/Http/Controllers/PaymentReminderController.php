<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Payment;
use App\Services\ManuscriptPreRunReviewService;
use App\Services\PaymentReminderService;
use App\Support\BusinessTimezone;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * POST /payments/unpaid/{customer}/remind — records a payment reminder the
 * page has just opened in WhatsApp (owner, 2026-12-07). The message is
 * rebuilt here from the live "Not paid yet" list, never taken from the browser.
 */
class PaymentReminderController extends Controller
{
    public function __construct(
        private readonly ManuscriptPreRunReviewService $review,
        private readonly PaymentReminderService $reminders,
        private readonly TenantContext $context,
    ) {}

    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorize('sendReminder', Payment::class);

        abort_unless($this->context->coversZone($customer->zone_id), 403);

        $month = BusinessTimezone::currentPeriod();
        $result = $this->review->unpaidForBillMonth($month, $customer->zone_id !== null ? [$customer->zone_id] : $this->context->zoneIds);
        $row = collect([...$result['unpaid'], ...$result['owing']])->firstWhere('uuid', $customer->uuid);

        if ($row === null) {
            return back()->with('error', "{$customer->name} has nothing left to pay this month — no reminder sent.");
        }

        $content = $this->reminders->compose($customer, $month, $row['owed'], $row['paid_amount'] ?? '0.00', $row['amount_due'] !== null);
        $this->reminders->record($customer, $month, $content, $request->user());

        return back()->with('success', "Reminder sent to {$customer->name}.");
    }
}
