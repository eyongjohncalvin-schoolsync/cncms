<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CancelFreeMonthGrantRequest;
use App\Models\Customer;
use App\Models\FreeMonthGrant;
use App\Services\FreeMonthGrantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The phone's free months for one customer (owner, 2026-11-28): the list,
 * and cancelling months given by mistake. Same service and policy as the
 * web (App\Http\Controllers\FreeMonthGrantController). Online only.
 */
class FreeMonthGrantController extends Controller
{
    public function __construct(
        private readonly FreeMonthGrantService $grants,
    ) {}

    /**
     * GET /api/v1/customers/{customer}/free-months
     */
    public function index(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);

        return response()->json(['data' => $this->grants->rowsFor($customer, $request->user())]);
    }

    /**
     * POST /api/v1/free-months/{freeMonthGrant}/cancel
     */
    public function cancel(CancelFreeMonthGrantRequest $request, FreeMonthGrant $freeMonthGrant): JsonResponse
    {
        $takenBack = $this->grants->cancelGroup($freeMonthGrant->group_uuid, $request->user(), $request->validated('reason'));

        return response()->json([
            'message' => "Free months cancelled — {$takenBack} month".($takenBack === 1 ? '' : 's').' taken back. The bill is charged again from this month.',
            'months_taken_back' => $takenBack,
            'data' => $this->grants->rowsFor($freeMonthGrant->customer, $request->user()),
        ]);
    }
}
