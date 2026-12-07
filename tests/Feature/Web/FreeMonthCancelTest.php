<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\Customer;
use App\Models\FreeMonthGrant;
use App\Models\Service;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\CustomerManuscriptRecalculationService;
use Database\Factories\CustomerFactory;
use Database\Factories\FreeMonthGrantFactory;
use Database\Factories\ZoneFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * POST /free-months/{grant}/cancel — free months given by mistake (owner,
 * 2026-11-28). Past (closed) months stay given; from the current month on
 * nothing is free and the bill comes back.
 */
class FreeMonthCancelTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();
        $this->travelTo(Carbon::parse('2026-11-10 09:00', 'Africa/Lagos'));

        $tv = Service::query()->where('slug', 'tv')->firstOrFail();
        $tv->update(['price' => 2500]);

        $this->customer = CustomerFactory::new()->create(['zone_id' => ZoneFactory::new()->create()->id, 'bill' => 2500, 'status' => 'active']);
        $this->customer->subscriptions()->create(['service_id' => $tv->id, 'price' => 2500]);
    }

    private function actAs(string $role): void
    {
        $user = User::query()->where('email', 'kelvin@shalomtech.dev')->firstOrFail();
        TenantUser::query()->where('user_id', $user->id)->update(['role' => $role, 'branch_id' => null]);
        $this->actingAs($user);
    }

    private function grant(string $start, int $months): FreeMonthGrant
    {
        return FreeMonthGrantFactory::new()->create(['customer_id' => $this->customer->id, 'start_period' => $start, 'months' => $months]);
    }

    private function billFor(string $period): string
    {
        return (string) app(CustomerManuscriptRecalculationService::class)
            ->recalculateOne($this->customer->fresh(), $period, trigger: 'test')
            ->bill;
    }

    public function test_cancelling_keeps_past_months_and_charges_the_bill_again_from_this_month(): void
    {
        // Oct–Dec free; October is closed, November's bill is already out.
        $grant = $this->grant('2026-10', 3);
        $this->assertSame(0, bccomp($this->billFor('2026-11'), '0', 2), 'November starts out free.');

        $this->actAs('admin');
        $this->post("/free-months/{$grant->uuid}/cancel", ['reason' => 'Given to the wrong customer'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $grant->refresh();
        $this->assertSame(FreeMonthGrant::STATUS_APPROVED, $grant->status);
        $this->assertSame(1, (int) $grant->months, 'October stays given.');
        $this->assertSame('2026-10', $grant->endPeriod());
        $this->assertNotNull($grant->cancelled_at);
        $this->assertStringContainsString('Given to the wrong customer', (string) $grant->cancel_reason);
        $this->assertStringContainsString('was 3 months', (string) $grant->cancel_reason);

        $november = $this->customer->manuscripts()->where('period', '2026-11')->sole();
        $this->assertSame(0, bccomp((string) $november->bill, '2500', 2), 'November is billed again.');
    }

    /**
     * Owner, 2026-12-07: a customer registered this month with this month
     * free, the free month cancelled so billing starts now. This month is
     * their first bill: billed once — no arrears, never owed + billed.
     */
    public function test_cancelling_a_new_customers_only_free_month_bills_this_month_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 09:00', 'Africa/Lagos'));
        $this->customer->update(['billing_starts_period' => '2026-12', 'connected_on' => '2026-12-02']);
        $grant = FreeMonthGrantFactory::new()->create([
            'customer_id' => $this->customer->id, 'start_period' => '2026-12', 'months' => 1, 'reason' => FreeMonthGrant::REASON_INSTALLATION_OFFER,
        ]);
        $this->assertSame(0, bccomp($this->billFor('2026-12'), '0', 2), 'December starts out free.');

        $this->actAs('admin');
        $this->post("/free-months/{$grant->uuid}/cancel", ['reason' => 'Bill should start this month'])->assertSessionHasNoErrors();

        $december = $this->customer->manuscripts()->where('period', '2026-12')->sole();
        $this->assertSame(0, bccomp((string) $december->bill, '2500', 2), "December's charge");
        $this->assertSame(0, bccomp((string) $december->total_arrears, '0', 2), 'A new customer owes nothing before their first bill');
        $this->assertSame(0, bccomp((string) $december->total_bill, '2500', 2), 'The first bill is the bill once');
    }

    public function test_months_that_have_not_started_are_cancelled_entirely(): void
    {
        $grant = $this->grant('2027-01', 2);

        $this->actAs('admin');
        $this->post("/free-months/{$grant->uuid}/cancel", ['reason' => 'Mistake'])->assertSessionHasNoErrors();

        $grant->refresh();
        $this->assertSame(FreeMonthGrant::STATUS_CANCELLED, $grant->status);
        $this->assertSame(2, (int) $grant->months);
    }

    public function test_every_service_of_the_request_is_cancelled_together(): void
    {
        $first = $this->grant('2027-01', 2);
        $second = FreeMonthGrantFactory::new()->create(['customer_id' => $this->customer->id, 'group_uuid' => $first->group_uuid, 'start_period' => '2027-01', 'months' => 2]);

        $this->actAs('admin');
        $this->post("/free-months/{$first->uuid}/cancel", ['reason' => 'Mistake'])->assertSessionHasNoErrors();

        $this->assertSame(FreeMonthGrant::STATUS_CANCELLED, $first->fresh()->status);
        $this->assertSame(FreeMonthGrant::STATUS_CANCELLED, $second->fresh()->status);
    }

    public function test_a_reason_is_required(): void
    {
        $grant = $this->grant('2027-01', 2);

        $this->actAs('admin');
        $this->post("/free-months/{$grant->uuid}/cancel", ['reason' => ''])->assertSessionHasErrors('reason');

        $this->assertSame(FreeMonthGrant::STATUS_APPROVED, $grant->fresh()->status);
    }

    public function test_months_already_over_cannot_be_cancelled(): void
    {
        $grant = $this->grant('2026-08', 2);

        $this->actAs('admin');
        $this->post("/free-months/{$grant->uuid}/cancel", ['reason' => 'Mistake'])->assertForbidden();
    }

    public function test_a_request_still_awaiting_approval_is_rejected_not_cancelled(): void
    {
        $grant = FreeMonthGrantFactory::new()->create(['customer_id' => $this->customer->id, 'status' => FreeMonthGrant::STATUS_PENDING_APPROVAL, 'start_period' => null]);

        $this->actAs('admin');
        $this->post("/free-months/{$grant->uuid}/cancel", ['reason' => 'Mistake'])->assertForbidden();
    }

    public function test_only_roles_allowed_to_cancel_free_months_can(): void
    {
        $grant = $this->grant('2027-01', 2);

        $this->actAs('worker');
        $this->post("/free-months/{$grant->uuid}/cancel", ['reason' => 'Mistake'])->assertForbidden();

        $this->assertSame(FreeMonthGrant::STATUS_APPROVED, $grant->fresh()->status);
    }

    public function test_the_customer_page_offers_cancel_only_when_allowed(): void
    {
        $this->grant('2027-01', 2);

        $this->actAs('admin');
        $this->get("/customers/{$this->customer->uuid}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('customer.free_months.grants.0.can.cancel', true));
    }
}
