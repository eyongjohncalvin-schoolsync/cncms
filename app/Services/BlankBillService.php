<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BlankBillPrint;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Manuscript;
use App\Models\Service;
use App\Models\Zone;
use App\Support\BranchPrices;
use App\Support\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Blank bills (owner, 2026-11-30): bills with no customer on them, for an
 * agent who meets a real customer the system doesn't know yet. The agent
 * writes the name in by hand, hands the bill over, and registers the
 * customer later through the normal flow (real connection date, missed
 * months as old debt).
 *
 * Each bill carries its own serial (BL-{year}-{6 digits}, series 'BL' of
 * document_counters) so it can never pass for a real bill number, and each
 * run is logged (blank_bill_prints) with who printed how many. The money
 * itself stays controlled by the numbered receipt books — a bill only asks
 * for money.
 *
 * The standard monthly price is printed: the default service's price at
 * the zone's branch (or the user's branch), else headquarters'.
 */
class BlankBillService
{
    public const int MAX_QUANTITY = 200;

    /** @var list<int> */
    public const array DENSITIES = [2, 3, 4];

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly ZoneCoverageService $coverage,
    ) {}

    /**
     * Reserves the serials and logs the run.
     */
    public function record(string $period, ?Zone $zone, int $quantity, int $density, ?int $userId): BlankBillPrint
    {
        $branchId = $zone?->branch_id ?? TenantContext::currentBranchId() ?? Branch::headquartersId();

        return DB::transaction(function () use ($period, $zone, $quantity, $density, $userId, $branchId): BlankBillPrint {
            $range = $this->numbers->nextRange(DocumentNumberService::BLANK_BILL, $quantity);

            return BlankBillPrint::query()->create([
                'period' => $period,
                'zone_id' => $zone?->id,
                'branch_id' => $branchId,
                'quantity' => $quantity,
                'serial_year' => $range['year'],
                'first_number' => $range['first'],
                'last_number' => $range['last'],
                'density' => $density,
                'price' => $this->standardPrice($branchId),
                'printed_by' => $userId,
            ]);
        });
    }

    /**
     * The PDF of a run — re-rendering an old run prints the same serials.
     */
    public function pdf(BlankBillPrint $print): string
    {
        return Pdf::loadView('pdf.bills._grid', [
            'bills' => $this->billData($print),
            'density' => $print->density,
            'template' => 'strip',
        ])->setPaper('a4', 'portrait')->output();
    }

    public function fileName(BlankBillPrint $print): string
    {
        return "blank-bills-{$print->period}-{$print->firstSerial()}.pdf";
    }

    /**
     * Per-bill data shaped like ManuscriptService::buildBillData(), with
     * `is_blank` telling the strip/compact templates to leave the customer
     * and money lines empty for the agent's pen.
     *
     * @return list<array<string, mixed>>
     */
    public function billData(BlankBillPrint $print): array
    {
        $zone = $print->zone;
        $company = Company::forBranch($print->branch_id) ?? Company::cached();
        $logoDataUri = $company?->logoDataUri();
        $periodLabel = Carbon::createFromFormat('!Y-m', $print->period)->format('F Y');
        $collectorName = $zone !== null ? ($this->coverage->responsibleNames([$zone->id])[$zone->id] ?? null) : null;

        $customer = new Customer(['name' => '', 'phone' => null, 'location' => null]);
        $customer->setRelation('zone', $zone);

        $manuscript = new Manuscript([
            'period' => $print->period,
            'bill' => $print->price ?? '0.00',
            'total_arrears' => '0.00',
            'credit' => '0.00',
            'total_bill' => '0.00',
        ]);

        return Collection::range($print->first_number, $print->last_number)
            ->map(fn (int $number): array => [
                'company' => $company,
                'customer' => $customer,
                'manuscript' => $manuscript,
                'period' => $print->period,
                'period_label' => $periodLabel,
                'deadline' => Company::paymentDeadlineLabel($print->period),
                'account_code' => '',
                'bill_number' => BlankBillPrint::serial($print->serial_year, $number),
                'logo_data_uri' => $logoDataUri,
                'collector_name' => $collectorName,
                'installation_balance' => '0.00',
                'one_off_balances' => [],
                'is_blank' => true,
                'blank_price' => $print->price,
            ])
            ->values()
            ->all();
    }

    /**
     * The default service's monthly price at a branch, or null when the
     * catalogue has no default service (the amount is then left blank).
     */
    public function standardPrice(?int $branchId): ?string
    {
        $service = Service::default();

        return $service !== null ? BranchPrices::for($branchId)->service($service) : null;
    }

    /**
     * The latest runs, newest first, for the Blank bills dialog.
     *
     * @return list<array{uuid: string, period: string, zone_name: ?string, quantity: int, first_serial: string, last_serial: string, density: int, price: ?string, printed_by: ?string, printed_at: string}>
     */
    public function recent(int $limit = 8): array
    {
        return BlankBillPrint::query()
            ->with(['zone:id,name', 'printer:id,name'])
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (BlankBillPrint $print): array => [
                'uuid' => $print->uuid,
                'period' => $print->period,
                'zone_name' => $print->zone?->name,
                'quantity' => $print->quantity,
                'first_serial' => $print->firstSerial(),
                'last_serial' => $print->lastSerial(),
                'density' => $print->density,
                'price' => $print->price,
                'printed_by' => $print->printer?->name,
                'printed_at' => $print->created_at->toIso8601String(),
            ])
            ->all();
    }
}
