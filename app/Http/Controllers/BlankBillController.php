<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\BlankBillPrint;
use App\Models\Manuscript;
use App\Models\Zone;
use App\Services\BlankBillService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Blank bills (owner, 2026-11-30) — see App\Services\BlankBillService.
 * Same gate as generating real bills (manuscripts.print_bills).
 *
 * POST /manuscripts/bills/blank reserves the serials, logs the run and
 * returns the PDF straight away (a few hundred cards at most — no queue).
 * GET  /manuscripts/bills/blank/{print} re-downloads an earlier run with
 * the same serials. GET /manuscripts/bills/blank lists the latest runs.
 */
class BlankBillController extends Controller
{
    public function __construct(
        private readonly BlankBillService $blankBills,
        private readonly TenantContext $context,
    ) {}

    public function index(): JsonResponse
    {
        $this->authorize('printBills', Manuscript::class);

        return response()->json(['prints' => $this->blankBills->recent()]);
    }

    public function store(Request $request): Response
    {
        $this->authorize('printBills', Manuscript::class);

        $validated = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'zone_uuid' => ['nullable', 'uuid'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.BlankBillService::MAX_QUANTITY],
            'density' => ['required', 'integer', Rule::in(BlankBillService::DENSITIES)],
        ], [
            'quantity.max' => 'Print at most '.BlankBillService::MAX_QUANTITY.' blank bills at a time.',
        ]);

        $zone = null;

        if (! empty($validated['zone_uuid'])) {
            $zone = Zone::query()->where('uuid', $validated['zone_uuid'])->first();

            if ($zone === null || ! $this->context->coversZone($zone->id)) {
                abort(422, 'Choose one of your zones.');
            }
        }

        $print = $this->blankBills->record($validated['period'], $zone, (int) $validated['quantity'], (int) $validated['density'], Auth::id());

        return $this->download($print);
    }

    public function show(BlankBillPrint $blankBillPrint): Response
    {
        $this->authorize('printBills', Manuscript::class);

        return $this->download($blankBillPrint);
    }

    private function download(BlankBillPrint $print): Response
    {
        return response($this->blankBills->pdf($print), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->blankBills->fileName($print).'"',
        ]);
    }
}
