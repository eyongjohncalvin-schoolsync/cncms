<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\MissingPhoneService;
use App\Services\ZoneService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/customers/missing-phone — the phone's "Missing phone number"
 * (owner, 2026-11-28), the same list as the web page
 * (App\Http\Controllers\MissingPhoneController): active customers with no
 * usable WhatsApp number. Returned whole; the phone searches it itself. A
 * zone-limited role gets only the zones it covers.
 */
class MissingPhoneController extends Controller
{
    public function __construct(
        private readonly MissingPhoneService $missingPhones,
        private readonly ZoneService $zones,
        private readonly TenantContext $context,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Customer::class);

        $zoneUuid = $request->string('zone_uuid')->toString() ?: null;
        $picked = $zoneUuid !== null ? $this->zones->all()->firstWhere('uuid', $zoneUuid)?->id : null;

        if ($picked !== null && ! $this->context->coversZone($picked)) {
            $picked = null;
        }

        return response()->json($this->missingPhones->forZones($picked ?? $this->context->zoneIds));
    }
}
