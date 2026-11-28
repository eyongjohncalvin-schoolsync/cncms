<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Customer;
use App\Services\BillNotificationService;
use App\Services\InvoiceService;
use App\Services\ManuscriptService;
use App\Services\SendQueueService;
use App\Support\PaymentReceiptLink;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class BillController extends Controller
{
    public function __construct(
        private readonly ManuscriptService $manuscripts,
        private readonly BillNotificationService $billNotifications,
        private readonly InvoiceService $invoices,
    ) {}

    /**
     * Single-customer bill slip PDF. See business-rules.md section 3 and
     * api-spec.md section 9.1: GET /api/v1/bills/{customer_uuid}/print?period=...
     * Renders whichever of the three bill templates (resources/views/pdf/
     * bills/{classic,compact,modern}.blade.php) the tenant has configured
     * via Settings > Bill Printing (Company::bill_template) — see
     * App\Http\Controllers\CustomerController::printBill(), this endpoint's
     * web-session twin, for the same fallback-to-'classic' logic.
     */
    public function print(Request $request, Customer $customer): Response
    {
        $this->authorize('printBill', $customer);

        $period = $request->string('period')->value() ?: null;

        $data = $this->manuscripts->billData($customer, $period);
        $company = $data['company'] ?? null;
        $template = in_array($company?->bill_template, Company::BILL_TEMPLATES, true)
            ? $company->bill_template
            : 'classic';

        // dompdf's font/rendering overhead routinely exceeds PHP's default
        // 128M memory_limit even for a single record (confirmed repeatedly
        // in this environment) — raise it just for this request rather
        // than globally, since ini_set('memory_limit', ...) is respected
        // at runtime on effectively every hosting setup, including ones
        // that don't allow editing php.ini directly.
        ini_set('memory_limit', '512M');

        return Pdf::loadView('pdf.bills.show', [...$data, 'template' => $template])->stream("bill-{$customer->uuid}.pdf");
    }

    /**
     * GET /api/v1/bills/{customer}/whatsapp-message — mobile counterpart of
     * the manual (free, no-Twilio) WhatsApp "Send Bill" flow already shipped
     * on the web Manuscripts page (App\Http\Controllers\ManuscriptController
     * ::index()'s `wa_link` column / ::sendBill()). The mobile app has no
     * Inertia props to read that from, so this exposes the same
     * BillNotificationService data as plain JSON. Gated by the same
     * 'printBill' ability CustomerPolicy already uses for bill-print access
     * (super/admin/manager/agent) — bill-notification content is exactly
     * the same "can this role see this customer's bill" data.
     *
     * Deliberately does NOT hand back a ready-made wa.me link: the mobile
     * client builds that itself from `message` + `phone` (see
     * mobile/src/utils/whatsapp.ts), so this only needs to return the two
     * raw ingredients plus an honest, non-error `reason` for why they might
     * be missing:
     *  - 'no_phone': the customer has no phone on file, or it doesn't
     *    normalize to a plausible Cameroon mobile number (~78% of legacy
     *    customers — see database-schema.md's known data-quality issues).
     *    The mobile UI must not show a broken/dead button for this case.
     *  - 'no_manuscript': the customer has no manuscript yet, so there is
     *    no real bill figure to send.
     *
     * A non-active customer is refused outright with a 422 ValidationException
     * (same shape as the printed-slip refusal in ManuscriptService::billData())
     * rather than a structured `reason` — a bill is only ever sent to an
     * active customer (owner decision, 2026-08), so this isn't a "maybe
     * later" missing-ingredient case the mobile UI should soft-handle.
     */
    public function whatsappMessage(Customer $customer): JsonResponse
    {
        $this->authorize('printBill', $customer);

        if ($customer->status !== 'active') {
            throw ValidationException::withMessages([
                'customer' => ["Bills are only sent for active customers. {$customer->name} is {$customer->status}."],
            ]);
        }

        $phone = $this->billNotifications->normalizedPhone($customer);
        $message = $this->billNotifications->composeMessage($customer);

        return response()->json([
            'data' => [
                'has_phone' => $phone !== null,
                'available' => $phone !== null && $message !== null,
                'reason' => match (true) {
                    $phone === null => 'no_phone',
                    $message === null && $customer->latestManuscript !== null => 'nothing_due',
                    $message === null => 'no_manuscript',
                    default => null,
                },
                'phone' => $phone,
                'message' => $message,
            ],
        ]);
    }

    /**
     * POST /api/v1/bills/{customer}/sent — the phone opened WhatsApp with
     * this customer's bill (whatsappMessage()), so record the send on their
     * latest bill exactly as the web "Send Bill" does: it leaves the To-send
     * list and "Not sent yet" bill printing skips it (owner, 2026-11-28).
     */
    public function markSent(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('printBill', $customer);

        $manuscript = $customer->latestManuscript;

        if ($manuscript === null || $this->billNotifications->composeMessage($customer, $manuscript) === null) {
            throw ValidationException::withMessages([
                'customer' => ["{$customer->name} has no bill to send."],
            ]);
        }

        app(SendQueueService::class)->recordBillSent(
            $manuscript,
            $request->user(),
            'whatsapp_manual',
            $this->billNotifications->normalizedPhone($customer),
        );

        return response()->json(['message' => 'Bill marked as sent.', 'period' => $manuscript->period]);
    }

    /**
     * GET /api/v1/bills/{customer}/history — the customer's last 12 bills
     * (each with its bill number and paid status, App\Services\InvoiceService)
     * plus signed statement-of-account links for the last 6 / 12 / 24 months
     * when the caller may print bills (CustomerPolicy::printBill). The
     * links open in the device browser, which has no Sanctum token.
     */
    public function history(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);

        $statementUrls = null;

        if ($request->user()->can('printBill', $customer)) {
            $to = Carbon::now()->format('Y-m');
            $statementUrls = [];

            foreach ([6, 12, 24] as $months) {
                $from = Carbon::now()->startOfMonth()->subMonthsNoOverflow($months - 1)->format('Y-m');
                $statementUrls[(string) $months] = PaymentReceiptLink::statement($customer, $from, $to);
            }
        }

        return response()->json([
            'data' => $this->invoices->billsFor($customer, 12),
            'statement_urls' => $statementUrls,
        ]);
    }
}
