<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBillCancellationRequest;
use App\Models\BillCancellation;
use App\Models\Customer;
use App\Services\BillCancellationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The phone's bill cancellations for one customer (owner, 2026-12-07): the
 * requests with their status, and asking to cancel a bill sent by mistake.
 * Same service, policy and form request as the web
 * (App\Http\Controllers\BillCancellationController); decisions are taken
 * from the inbox (Api\InboxController). Online only.
 */
class BillCancellationController extends Controller
{
    public function __construct(
        private readonly BillCancellationService $cancellations,
    ) {}

    /**
     * GET /api/v1/customers/{customer}/bill-cancellations
     */
    public function index(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $this->authorize('viewAny', BillCancellation::class);

        return response()->json(['data' => $this->cancellations->forCustomer($customer, $request->user())]);
    }

    /**
     * POST /api/v1/customers/{customer}/bill-cancellations
     */
    public function store(StoreBillCancellationRequest $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);

        $validated = $request->validated();
        $partial = $validated['type'] === 'partial';

        $cancellation = $this->cancellations->request(
            $customer,
            $validated['from_period'],
            $partial ? $validated['from_period'] : $validated['to_period'],
            $partial ? number_format((float) $validated['amount'], 2, '.', '') : null,
            $validated['reason'],
            $request->user(),
        );

        return response()->json([
            'message' => 'Bill cancellation of '.number_format((float) $cancellation->total, 0, '.', ',').' FCFA asked for. Someone else must approve it.',
            'data' => $this->cancellations->forCustomer($customer, $request->user()),
        ], 201);
    }
}
