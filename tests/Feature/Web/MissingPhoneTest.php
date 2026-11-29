<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\Customer;
use App\Models\TenantUser;
use App\Models\User;
use Database\Factories\CustomerFactory;
use Database\Factories\ZoneFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * "Missing phone number" (owner, 2026-11-28) — GET /customers/missing-phone
 * and GET /api/v1/customers/missing-phone: active customers with no usable
 * WhatsApp number (App\Services\MissingPhoneService), fenced to the zones a
 * role covers.
 */
class MissingPhoneTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();
    }

    private function actingAsRole(string $role): void
    {
        $user = User::query()->where('email', 'kelvin@shalomtech.dev')->firstOrFail();
        TenantUser::query()->where('user_id', $user->id)->update(['role' => $role, 'branch_id' => null]);

        $this->actingAs($user);
    }

    public function test_lists_active_customers_with_no_or_an_unusable_number(): void
    {
        $zone = ZoneFactory::new()->create();
        $none = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'phone' => null]);
        $bad = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'phone' => '6770']);
        $good = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'phone' => '+237 677 44 06 70']);
        $disconnected = CustomerFactory::new()->create(['zone_id' => $zone->id, 'phone' => null, 'status' => 'disconnected']);
        // A reserved VIP nobody bills needs no number (owner, 2026-11-29).
        $vip = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'phone' => null, 'level' => Customer::LEVEL_VIP, 'vip_billed' => false]);

        $this->actingAsRole('manager');

        $response = $this->get('/customers/missing-phone?zone_uuid='.$zone->uuid)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Customers/MissingPhone')
                ->where('summary', ['missing' => 2, 'total' => 3])
                ->where('zoneCounts.0.missing', 2)
                ->where('canEdit', true));

        $rows = collect($response->viewData('page')['props']['customers']['data'])->keyBy('uuid');

        $this->assertEqualsCanonicalizing([$none->uuid, $bad->uuid], $rows->keys()->all());
        $this->assertNull($rows[$none->uuid]['phone']);
        $this->assertSame('6770', $rows[$bad->uuid]['phone']);
        $this->assertFalse($rows->has($good->uuid));
        $this->assertFalse($rows->has($disconnected->uuid));
        $this->assertFalse($rows->has($vip->uuid));
    }

    public function test_search_narrows_the_list(): void
    {
        $zone = ZoneFactory::new()->create();
        $match = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'phone' => null, 'name' => 'Zebulon Findme']);
        CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'phone' => null, 'name' => 'Other Person']);

        $this->actingAsRole('manager');

        $response = $this->get('/customers/missing-phone?zone_uuid='.$zone->uuid.'&search=findme')->assertOk();

        $this->assertSame([$match->uuid], array_column($response->viewData('page')['props']['customers']['data'], 'uuid'));
    }

    public function test_the_phone_gets_only_the_zones_its_role_covers(): void
    {
        $ownZone = ZoneFactory::new()->create();
        $otherZone = ZoneFactory::new()->create();
        $mine = CustomerFactory::new()->active()->create(['zone_id' => $ownZone->id, 'phone' => null]);
        $notMine = CustomerFactory::new()->active()->create(['zone_id' => $otherZone->id, 'phone' => null]);

        $response = $this->withToken($this->tokenForAgentCovering($ownZone))
            ->getJson('/api/v1/customers/missing-phone?zone_uuid='.$otherZone->uuid)
            ->assertOk()
            ->assertJsonStructure(['summary' => ['missing', 'total'], 'zones', 'customers']);

        $uuids = array_column($response->json('customers'), 'uuid');
        $this->assertContains($mine->uuid, $uuids);
        $this->assertNotContains($notMine->uuid, $uuids);
    }
}
