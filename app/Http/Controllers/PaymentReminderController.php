<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Payment;
use App\Services\PaymentReminderService;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * POST /payments/unpaid/{customer}/remind — records a payment reminder the
 * page has just opened in WhatsApp (owner, 2026-12-07). The message is
 * rebuilt from the live "Not paid yet" list, never taken from the browser.
 */
class PaymentReminderController extends Controller
{
    public function __construct(
        private readonly PaymentReminderService $reminders,
        private readonly TenantContext $context,
    ) {}

    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorize('sendReminder', Payment::class);

        abort_unless($this->context->coversZone($customer->zone_id), 403);

        if ($this->reminders->send($customer, $request->user(), $this->context->zoneIds) === null) {
            return back()->with('error', "{$customer->name} has nothing left to pay this month — no reminder sent.");
        }

        return back()->with('success', "Reminder sent to {$customer->name}.");
    }
}
