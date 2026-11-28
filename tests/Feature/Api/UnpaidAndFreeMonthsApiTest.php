<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\FreeMonthGrant;
use Database\Factories\CustomerFactory;
use Database\Factories\FreeMonthGrantFactory;
use Database\Factories\PaymentFactory;
use Database\Factories\ZoneFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * The phone's "Not paid yet" (GET /api/v1/payments/unpaid) and free months
 * (GET /api/v1/customers/{uuid}/free-months, POST /api/v1/free-months/{uuid}/cancel)
 * — owner, 2026-11-28. Same services and policies as the web.
 */
class UnpaidAndFreeMonthsApiTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();
        $this->travelTo(Carbon::parse('2026-11-10 09:00', 'Africa/Lagos'));
    }

    public function test_the_unpaid_list_splits_unpaid_from_waiting_for_verification(): void
    {
        $zone = ZoneFactory::new()->create();
        $unpaid = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'bill' => 2500]);
        $pending = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'bill' => 2500]);
        PaymentFactory::new()->create(['customer_id' => $pending->id, 'amount' => 2500, 'verification_status' => 'pending', 'processed_period' => null]);

        $response = $this->withToken($this->tokenForRole('manager'))
            ->getJson('/api/v1/payments/unpaid?zone_uuid='.$zone->uuid)
            ->assertOk()
            ->assertJsonPath('month', '2026-11')
            ->assertJsonPath('summary.unpaid_count', 1)
            ->assertJsonPath('summary.pending_count', 1);

        $this->assertSame([$unpaid->uuid], array_column($response->json('unpaid'), 'uuid'));
        $this->assertSame([$pending->uuid], array_column($response->json('pending'), 'uuid'));
    }

    public function test_a_zone_limited_role_gets_only_its_own_zones(): void
    {
        $ownZone = ZoneFactory::new()->create();
        $otherZone = ZoneFactory::new()->create();
        $mine = CustomerFactory::new()->active()->create(['zone_id' => $ownZone->id, 'bill' => 2500]);
        $notMine = CustomerFactory::new()->active()->create(['zone_id' => $otherZone->id, 'bill' => 2500]);

        $response = $this->withToken($this->tokenForAgentCovering($ownZone))
            ->getJson('/api/v1/payments/unpaid?zone_uuid='.$otherZone->uuid)
            ->assertOk();

        $uuids = array_column($response->json('unpaid'), 'uuid');
        $this->assertContains($mine->uuid, $uuids);
        $this->assertNotContains($notMine->uuid, $uuids);
    }

    public function test_a_role_without_the_permission_cannot_see_the_unpaid_list(): void
    {
        $this->withToken($this->tokenForRole('worker'))->getJson('/api/v1/payments/unpaid')->assertForbidden();
    }

    public function test_free_months_are_listed_and_can_be_cancelled_from_the_phone(): void
    {
        $customer = CustomerFactory::new()->active()->create(['zone_id' => ZoneFactory::new()->create()->id, 'bill' => 2500]);
        $grant = FreeMonthGrantFactory::new()->create(['customer_id' => $customer->id, 'start_period' => '2027-01', 'months' => 2]);
        $token = $this->tokenForRole('admin');

        $this->withToken($token)->getJson("/api/v1/customers/{$customer->uuid}/free-months")
            ->assertOk()
            ->assertJsonPath('data.0.uuid', $grant->uuid)
            ->assertJsonPath('data.0.can.cancel', true);

        $this->withToken($token)->postJson("/api/v1/free-months/{$grant->uuid}/cancel", ['reason' => 'Wrong customer'])
            ->assertOk()
            ->assertJsonPath('months_taken_back', 2)
            ->assertJsonPath('data.0.status', FreeMonthGrant::STATUS_CANCELLED);
    }

    public function test_cancelling_from_the_phone_needs_a_reason_and_the_permission(): void
    {
        $customer = CustomerFactory::new()->active()->create(['zone_id' => ZoneFactory::new()->create()->id, 'bill' => 2500]);
        $grant = FreeMonthGrantFactory::new()->create(['customer_id' => $customer->id, 'start_period' => '2027-01', 'months' => 2]);

        $this->withToken($this->tokenForRole('admin'))->postJson("/api/v1/free-months/{$grant->uuid}/cancel", ['reason' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->withToken($this->tokenForRole('worker'))->postJson("/api/v1/free-months/{$grant->uuid}/cancel", ['reason' => 'Mistake'])
            ->assertForbidden();

        $this->assertSame(FreeMonthGrant::STATUS_APPROVED, $grant->fresh()->status);
    }
}
