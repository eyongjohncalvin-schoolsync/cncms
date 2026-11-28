<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\TenantUser;
use App\Models\User;
use Database\Factories\CustomerFactory;
use Database\Factories\ManuscriptFactory;
use Database\Factories\PaymentFactory;
use Database\Factories\ZoneFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * GET /payments/unpaid — "Not paid yet" (owner, 2026-11-28): who has not
 * paid a month's bill, live, before the next manuscript is generated.
 * App\Http\Controllers\UnpaidCustomersController over
 * App\Services\ManuscriptPreRunReviewService::unpaidForBillMonth().
 */
class UnpaidCustomersTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();

        Carbon::setTestNow('2026-11-20 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function actingAsRole(string $role): void
    {
        $user = User::query()->where('email', 'kelvin@shalomtech.dev')->firstOrFail();
        TenantUser::query()->where('user_id', $user->id)->update(['role' => $role, 'branch_id' => null]);

        $this->actingAs($user);
    }

    /**
     * @return list<string>
     */
    private function uuids(TestResponse $response): array
    {
        return array_column($response->viewData('page')['props']['customers']['data'], 'uuid');
    }

    public function test_it_lists_who_has_not_paid_this_months_bill_before_the_next_manuscript(): void
    {
        $this->actingAsRole('admin');
        $zone = ZoneFactory::new()->create();

        // Billed for November, paid nothing since.
        $unpaid = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'bill' => 2500]);
        ManuscriptFactory::new()->forPeriod('2026-11')->create([
            'customer_id' => $unpaid->id, 'bill' => 2500, 'total_arrears' => 1500, 'credit' => 0, 'total_bill' => 4000, 'payment_expiration' => null,
        ]);

        // Paid (verified) since the November bills.
        $paid = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'bill' => 2500]);
        PaymentFactory::new()->create(['customer_id' => $paid->id, 'amount' => 2500, 'verification_status' => 'verified', 'processed_period' => null]);

        // Paid, but the payment is still waiting for verification.
        $pending = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'bill' => 2500]);
        PaymentFactory::new()->create(['customer_id' => $pending->id, 'amount' => 2000, 'verification_status' => 'pending', 'processed_period' => null]);

        // A payment already consumed by the November run paid October's bill, not November's.
        $paidOnlyLastMonth = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'bill' => 2500]);
        PaymentFactory::new()->create(['customer_id' => $paidOnlyLastMonth->id, 'amount' => 2500, 'verification_status' => 'verified', 'processed_period' => '2026-11']);

        // Prepaid months still running.
        $prepaid = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'bill' => 2500]);
        ManuscriptFactory::new()->forPeriod('2026-11')->create([
            'customer_id' => $prepaid->id, 'bill' => 2500, 'total_arrears' => 0, 'credit' => 0, 'total_bill' => 0, 'payment_expiration' => '2027-02-15',
        ]);

        $disconnected = CustomerFactory::new()->disconnected()->create(['zone_id' => $zone->id, 'bill' => 2500]);

        $response = $this->get('/payments/unpaid?month=2026-11&zone_uuid='.$zone->uuid)->assertOk();

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Payments/Unpaid')
            ->where('month', '2026-11')
            ->where('filters.tab', 'unpaid')
            ->where('summary.unpaid_count', 2)
            ->where('summary.pending_count', 1)
            ->where('summary.pending_total', '2000.00'));

        $uuids = $this->uuids($response);
        $this->assertContains($unpaid->uuid, $uuids);
        $this->assertContains($paidOnlyLastMonth->uuid, $uuids);
        $this->assertNotContains($paid->uuid, $uuids);
        $this->assertNotContains($pending->uuid, $uuids);
        $this->assertNotContains($prepaid->uuid, $uuids);
        $this->assertNotContains($disconnected->uuid, $uuids);

        $row = collect($response->viewData('page')['props']['customers']['data'])->firstWhere('uuid', $unpaid->uuid);
        $this->assertSame('4000.00', $row['amount_due']);
        $this->assertSame('2500.00', $row['bill']);
        $this->assertSame($unpaid->accountCode(), $row['account_code']);

        $pendingTab = $this->get('/payments/unpaid?month=2026-11&tab=pending&zone_uuid='.$zone->uuid)->assertOk();
        $this->assertSame([$pending->uuid], $this->uuids($pendingTab));
        $this->assertSame('2000.00', $pendingTab->viewData('page')['props']['customers']['data'][0]['pending_amount']);
    }

    public function test_search_narrows_the_list(): void
    {
        $this->actingAsRole('admin');
        $zone = ZoneFactory::new()->create();

        $wanted = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'bill' => 2500, 'name' => 'Ayuk Unique Testname']);
        $other = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'bill' => 2500, 'name' => 'Someone Else']);

        $uuids = $this->uuids($this->get('/payments/unpaid?search=unique+testname&zone_uuid='.$zone->uuid)->assertOk());

        $this->assertSame([$wanted->uuid], $uuids);
        $this->assertNotContains($other->uuid, $uuids);
    }

    public function test_a_future_or_malformed_month_falls_back_to_the_current_month(): void
    {
        $this->actingAsRole('admin');

        $this->get('/payments/unpaid?month=2027-01')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('month', '2026-11'));

        $this->get('/payments/unpaid?month=nonsense')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('month', '2026-11'));
    }

    public function test_record_payment_is_offered_only_for_the_current_month(): void
    {
        $this->actingAsRole('admin');

        $this->get('/payments/unpaid')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canRecordPayment', true));

        $this->get('/payments/unpaid?month=2026-10')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('month', '2026-10')->where('canRecordPayment', false));
    }

    public function test_a_manager_sees_it_and_a_worker_does_not(): void
    {
        $this->actingAsRole('manager');
        $this->get('/payments/unpaid')->assertOk();

        $this->actingAsRole('worker');
        $this->get('/payments/unpaid')->assertForbidden();
    }

    public function test_a_zone_limited_role_sees_only_the_zones_it_covers(): void
    {
        $ownZone = ZoneFactory::new()->create();
        $otherZone = ZoneFactory::new()->create();

        $mine = CustomerFactory::new()->active()->create(['zone_id' => $ownZone->id, 'bill' => 2500]);
        $notMine = CustomerFactory::new()->active()->create(['zone_id' => $otherZone->id, 'bill' => 2500]);

        $this->tokenForAgentCovering($ownZone);
        $this->actingAs(User::query()->where('email', 'kelvin@shalomtech.dev')->firstOrFail());

        $response = $this->get('/payments/unpaid')->assertOk();
        $uuids = $this->uuids($response);
        $this->assertContains($mine->uuid, $uuids);
        $this->assertNotContains($notMine->uuid, $uuids);

        // Picking a zone they don't cover is ignored, never widened to it.
        $uuids = $this->uuids($this->get('/payments/unpaid?zone_uuid='.$otherZone->uuid)->assertOk());
        $this->assertNotContains($notMine->uuid, $uuids);
        $this->assertSame([$ownZone->uuid], array_column($response->viewData('page')['props']['zones'], 'uuid'));
    }
}
