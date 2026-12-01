<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Tenant;
use App\Services\ManuscriptService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The customer's actual bill (the same PDF staff print) behind a signed,
 * public link — what the WhatsApp bill message from the To-send list points
 * at (App\Support\PaymentReceiptLink::bill()). Outside ['auth', 'tenant.web']
 * like the shared receipt and statement PDFs: the tenant and the period
 * travel in the signed URL, so none of them can be tampered with.
 */
class SharedBillController extends Controller
{
    public function __construct(
        private readonly ManuscriptService $manuscripts,
    ) {}

    public function show(Request $request, string $customerUuid): Response
    {
        $tenant = Tenant::find((string) $request->query('tenant', ''));
        abort_if($tenant === null, 404);

        tenancy()->initialize($tenant);

        $customer = Customer::query()->where('uuid', $customerUuid)->first();
        $period = $request->query('period');
        abort_if($customer === null || ! is_string($period) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1, 404);

        // Same guards as printing: only an active, billed customer has a bill.
        try {
            $data = $this->manuscripts->billData($customer, $period);
        } catch (ValidationException) {
            abort(404);
        }

        $company = $data['company'] ?? null;
        $template = in_array($company?->bill_template, Company::BILL_TEMPLATES, true) ? $company->bill_template : 'classic';

        return Pdf::loadView('pdf.bills.show', [...$data, 'template' => $template])
            ->stream("bill-{$data['account_code']}-{$period}.pdf");
    }
}
