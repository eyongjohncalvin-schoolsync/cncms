<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\BillCancellation;
use App\Models\Customer;
use App\Models\Service;
use App\Services\CustomerManuscriptRecalculationService;
use Database\Factories\CustomerFactory;
use Database\Factories\FreeMonthGrantFactory;
use Database\Factories\ZoneFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * Bill cancellation on the phone (owner, 2026-12-07): the customer's list
 * and request (GET/POST /api/v1/customers/{uuid}/bill-cancellations), and the
 * decision from the inbox (POST /api/v1/inbox/bill-cancellations/{uuid}/…).
 * Same service and policy as the web.
 */
class BillCancellationApiTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    /** Someone other than the signed-in user, who asked for a cancellation. */
    private const int SOMEONE_ELSE = 987654;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();

        $tv = Service::query()->where('slug', 'tv')->firstOrFail();
        $tv->update(['price' => 2500]);

        $this->customer = CustomerFactory::new()->create(['zone_id' => ZoneFactory::new()->create()->id, 'bill' => 2500, 'others' => 0, 'status' => 'active']);
        $this->customer->subscriptions()->create(['service_id' => $tv->id, 'price' => 2500]);
        FreeMonthGrantFactory::new()->create(['customer_id' => $this->customer->id, 'start_period' => '2026-09', 'months' => 3]);

        $this->travelTo(Carbon::parse('2026-12-10 09:00', 'Africa/Lagos'));
        app(CustomerManuscriptRecalculationService::class)->recalculateOne($this->customer->fresh(), '2026-12', trigger: 'test');
    }

    private function askDecember(string $token): BillCancellation
    {
        $this->withToken($token)->postJson("/api/v1/customers/{$this->customer->uuid}/bill-cancellations", [
            'type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Told the bill starts in January',
        ])->assertCreated();

        return BillCancellation::query()->where('customer_id', $this->customer->id)->sole();
    }

    public function test_the_phone_lists_the_open_months_and_asks_to_cancel_a_bill(): void
    {
        $token = $this->tokenForRole('manager');

        $this->withToken($token)->getJson("/api/v1/customers/{$this->customer->uuid}/bill-cancellations")
            ->assertOk()
            ->assertJsonPath('data.can_request', true)
            ->assertJsonPath('data.months.0.period', '2026-12')
            ->assertJsonPath('data.months.0.charge', '2500.00')
            ->assertJsonPath('data.cancellations', []);

        $response = $this->withToken($token)->postJson("/api/v1/customers/{$this->customer->uuid}/bill-cancellations", [
            'type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Told the bill starts in January',
        ])->assertCreated()
            ->assertJsonPath('data.cancellations.0.status', BillCancellation::STATUS_PENDING_APPROVAL)
            ->assertJsonPath('data.cancellations.0.billed_from', '2027-01');

        $this->assertStringContainsString('2,500 FCFA', $response->json('message'));
    }

    public function test_a_partial_cancellation_needs_an_amount(): void
    {
        $this->withToken($this->tokenForRole('manager'))
            ->postJson("/api/v1/customers/{$this->customer->uuid}/bill-cancellations", ['type' => 'partial', 'from_period' => '2026-12', 'reason' => 'x'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');
    }

    public function test_a_closed_month_cannot_be_cancelled_from_the_phone(): void
    {
        $this->withToken($this->tokenForRole('manager'))
            ->postJson("/api/v1/customers/{$this->customer->uuid}/bill-cancellations", ['type' => 'full', 'from_period' => '2026-11', 'to_period' => '2026-11', 'reason' => 'x'])
            ->assertUnprocessable();

        $this->assertSame(0, BillCancellation::query()->count());
    }

    public function test_the_approver_finds_it_in_the_inbox_and_approves_it(): void
    {
        $cancellation = $this->askDecember($this->tokenForRole('manager'));
        $cancellation->update(['requested_by' => self::SOMEONE_ELSE]);
        $token = $this->tokenForRole('admin');

        $inbox = $this->withToken($token)->getJson('/api/v1/inbox')->assertOk();
        $item = collect($inbox->json('data'))->firstWhere('key', "bill_cancellation:{$cancellation->uuid}");
        $this->assertNotNull($item, 'The cancellation waits in the approver\'s inbox.');
        $this->assertSame(['approve', 'reject'], $item['actions']);
        $this->assertSame('2500.00', $item['amount']);

        $this->withToken($token)->postJson("/api/v1/inbox/bill-cancellations/{$cancellation->uuid}/approve")
            ->assertOk()
            ->assertJsonPath('message', 'Bill cancelled. The bill is worked out again; a bill already sent goes back on the list to send.');

        $this->assertSame(BillCancellation::STATUS_APPROVED, $cancellation->fresh()->status);
        $this->assertSame(0, bccomp((string) $this->customer->manuscripts()->where('period', '2026-12')->sole()->bill, '0', 2), 'December is no longer billed.');
    }

    public function test_the_asker_never_sees_their_own_request_to_decide(): void
    {
        $token = $this->tokenForRole('manager');
        $cancellation = $this->askDecember($token);

        $inbox = $this->withToken($token)->getJson('/api/v1/inbox')->assertOk();
        $this->assertNull(collect($inbox->json('data'))->firstWhere('key', "bill_cancellation:{$cancellation->uuid}"));

        $this->withToken($token)->postJson("/api/v1/inbox/bill-cancellations/{$cancellation->uuid}/approve")->assertForbidden();
        $this->assertSame(BillCancellation::STATUS_PENDING_APPROVAL, $cancellation->fresh()->status);
    }

    public function test_the_approver_can_reject_it_from_the_inbox(): void
    {
        $cancellation = $this->askDecember($this->tokenForRole('manager'));
        $cancellation->update(['requested_by' => self::SOMEONE_ELSE]);

        $this->withToken($this->tokenForRole('admin'))
            ->postJson("/api/v1/inbox/bill-cancellations/{$cancellation->uuid}/reject", ['reason' => 'The customer agreed to December'])
            ->assertOk();

        $cancellation->refresh();
        $this->assertSame(BillCancellation::STATUS_REJECTED, $cancellation->status);
        $this->assertSame('The customer agreed to December', $cancellation->rejection_reason);
    }

    public function test_a_role_without_the_permissions_cannot_see_or_ask(): void
    {
        $token = $this->tokenForRole('worker');

        $this->withToken($token)->getJson("/api/v1/customers/{$this->customer->uuid}/bill-cancellations")->assertForbidden();
        $this->withToken($token)->postJson("/api/v1/customers/{$this->customer->uuid}/bill-cancellations", [
            'type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'x',
        ])->assertForbidden();
    }
}
