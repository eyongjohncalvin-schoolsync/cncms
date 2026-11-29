<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Customer;
use App\Support\CameroonPhone;

/**
 * "Missing phone number" (owner, 2026-11-28): the active customers with no
 * usable WhatsApp number, so agents can collect numbers as they visit and
 * more bills go out on WhatsApp instead of paper. "Usable" is exactly the
 * rule WhatsApp sending uses (App\Support\CameroonPhone::forWhatsapp()), so
 * a number shown here as wrong is one the To-send list cannot use either.
 *
 * Archived customers never appear (SoftDeletes); the branch fence comes
 * from Customer's own scope, the zone fence from $zoneIds.
 */
class MissingPhoneService
{
    /**
     * @param  int|array<int, int>|null  $zoneIds  null = every zone.
     * @return array{
     *     summary: array{missing: int, total: int},
     *     zones: list<array{zone_uuid: ?string, zone_name: string, missing: int, total: int}>,
     *     customers: list<array{uuid: string, name: string, account_code: string, zone_uuid: ?string, zone_name: ?string, phone: ?string, location: ?string}>
     * }
     */
    public function forZones(int|array|null $zoneIds): array
    {
        $customers = Customer::query()
            ->with('zone:id,uuid,name')
            ->where('status', 'active')
            // VIPs not billed get no bill, so no number is needed (owner, 2026-11-29).
            ->billed()
            ->when($zoneIds !== null, fn ($query) => $query->whereIn('zone_id', (array) $zoneIds))
            ->get(['id', 'uuid', 'name', 'phone', 'location', 'zone_id', 'branch_id']);

        $missing = $customers
            ->filter(fn (Customer $customer): bool => CameroonPhone::forWhatsapp($customer->phone) === null)
            ->sortBy(fn (Customer $customer): string => mb_strtolower(($customer->zone?->name ?? '')."\0".$customer->name))
            ->values();

        $zones = $customers
            ->groupBy(fn (Customer $customer): int => (int) $customer->zone_id)
            ->map(function ($group) use ($missing): array {
                $zone = $group->first()->zone;

                return [
                    'zone_uuid' => $zone?->uuid,
                    'zone_name' => $zone?->name ?? 'No zone',
                    'missing' => $missing->where('zone_id', $group->first()->zone_id)->count(),
                    'total' => $group->count(),
                ];
            })
            ->filter(fn (array $zone): bool => $zone['missing'] > 0)
            ->sortByDesc('missing')
            ->values()
            ->all();

        return [
            'summary' => ['missing' => $missing->count(), 'total' => $customers->count()],
            'zones' => $zones,
            'customers' => $missing->map(fn (Customer $customer): array => [
                'uuid' => $customer->uuid,
                'name' => $customer->name,
                'account_code' => $customer->accountCode(),
                'zone_uuid' => $customer->zone?->uuid,
                'zone_name' => $customer->zone?->name,
                // A wrong number still shows, so the agent knows to correct it.
                'phone' => $customer->phone !== null && trim($customer->phone) !== '' ? $customer->phone : null,
                'location' => $customer->location,
            ])->all(),
        ];
    }
}
