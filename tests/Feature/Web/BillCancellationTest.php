<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\BillCancellation;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Manuscript;
use App\Models\Payment;
use App\Models\Service;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\BillNotificationService;
use App\Services\CustomerManuscriptRecalculationService;
use App\Services\SendQueueService;
use Database\Factories\BillCancellationFactory;
use Database\Factories\CustomerFactory;
use Database\Factories\FreeMonthGrantFactory;
use Database\Factories\PaymentFactory;
use Database\Factories\ZoneFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * Cancelling a customer's bill sent by mistake (owner, 2026-12-06). The
 * owner's case: connected in September, told the bill starts in January,
 * but the office gave Sep–Nov free so December was billed. December's bill
 * is cancelled and January is billed once — not owed + billed.
 */
class BillCancellationTest extends TestCase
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

        // Sep–Nov free; November is closed, December's bill is out, January's generated in advance.
        FreeMonthGrantFactory::new()->create(['customer_id' => $this->customer->id, 'start_period' => '2026-09', 'months' => 3]);

        $this->travelTo(Carbon::parse('2026-11-20 09:00', 'Africa/Lagos'));
        $this->recalculate('2026-11');
        $this->travelTo(Carbon::parse('2026-12-10 09:00', 'Africa/Lagos'));
        $this->recalculate('2026-12');
        $this->recalculate('2027-01');
    }

    private function recalculate(string $period): void
    {
        app(CustomerManuscriptRecalculationService::class)->recalculateOne($this->customer->fresh(), $period, trigger: 'test');
    }

    private function bill(string $period): Manuscript
    {
        return $this->customer->manuscripts()->where('period', $period)->sole();
    }

    private function actAs(string $role): User
    {
        $user = User::query()->where('email', 'kelvin@shalomtech.dev')->firstOrFail();
        TenantUser::query()->where('user_id', $user->id)->update(['role' => $role, 'branch_id' => null]);
        $this->actingAs($user);

        return $user;
    }

    /** Asks as a manager, then hands the request to someone else so the signed-in user may decide it. */
    private function askAsSomeoneElse(array $payload): BillCancellation
    {
        $this->actAs('manager');
        $this->post("/customers/{$this->customer->uuid}/bill-cancellations", $payload)->assertSessionHasNoErrors();

        $cancellation = BillCancellation::query()->where('customer_id', $this->customer->id)->latest('id')->firstOrFail();
        $cancellation->update(['requested_by' => self::SOMEONE_ELSE]);

        return $cancellation;
    }

    private function assertMoney(string $expected, mixed $actual, string $message = ''): void
    {
        $this->assertSame(0, bccomp((string) $actual, $expected, 2), $message." (expected {$expected}, got {$actual})");
    }

    public function test_before_the_cancellation_december_is_billed_and_january_is_owed_plus_billed(): void
    {
        $this->assertMoney('2500', $this->bill('2026-12')->total_bill, 'December: billed once after the free months');
        $this->assertMoney('5000', $this->bill('2027-01')->total_bill, 'January: December owed + January');
    }

    public function test_cancelling_december_bills_the_customer_from_january_once(): void
    {
        $this->bill('2026-12')->update(['sent_log' => [['channel' => 'whatsapp', 'at' => now()->toIso8601String(), 'by' => null, 'to' => null]]]);

        $cancellation = $this->askAsSomeoneElse(['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Told at connection the bill starts in January']);
        $this->assertSame(BillCancellation::STATUS_PENDING_APPROVAL, $cancellation->status);
        $this->assertMoney('2500', $cancellation->total);

        $this->actAs('admin');
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertSessionHas('success');

        $this->assertSame(BillCancellation::STATUS_APPROVED, $cancellation->fresh()->status);

        $december = $this->bill('2026-12');
        $this->assertMoney('0', $december->bill, "December's charge — the collector's target — is gone");
        $this->assertMoney('2500', $december->cancelled_value);
        $this->assertMoney('0', $december->total_bill);
        $this->assertTrue($december->covered, 'A cancelled month is covered: the next month is billed once');
        $this->assertSame('CANCELLED', $december->expiryLabel());
        $this->assertTrue($december->needs_resend, 'December was already sent: it goes back on the list');

        $january = $this->bill('2027-01');
        $this->assertMoney('2500', $january->bill);
        $this->assertMoney('2500', $january->total_bill, 'January is billed once, not owed + billed');
        $this->assertMoney('0', $january->total_arrears);
        $this->assertFalse($january->needs_resend, 'January was never sent');
    }

    public function test_bill_them_from_february_cancels_december_and_january(): void
    {
        $cancellation = $this->askAsSomeoneElse(['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2027-01', 'reason' => 'Promised February']);
        $this->assertMoney('5000', $cancellation->total, "December's charge + January's charge (not January's total due)");

        $this->actAs('admin');
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertSessionHas('success');

        $this->assertMoney('0', $this->bill('2026-12')->total_bill);
        $this->assertMoney('0', $this->bill('2027-01')->bill);
        $this->assertMoney('0', $this->bill('2027-01')->total_bill);

        // February, when it is generated, is billed once.
        $this->recalculate('2027-02');
        $this->assertMoney('2500', $this->bill('2027-02')->total_bill);
    }

    public function test_part_of_a_bill_is_cancelled(): void
    {
        $cancellation = $this->askAsSomeoneElse(['type' => 'partial', 'from_period' => '2026-12', 'amount' => '1000', 'reason' => 'Billed the wrong price']);
        $this->assertMoney('1000', $cancellation->total);
        $this->assertSame('2026-12', $cancellation->to_period);

        $this->actAs('admin');
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertSessionHas('success');

        $december = $this->bill('2026-12');
        $this->assertMoney('1500', $december->bill, 'The collector is now asked for 1,500');
        $this->assertMoney('1000', $december->cancelled_value);
        $this->assertMoney('1500', $december->total_bill);
        $this->assertTrue($december->isCorrected());
        $this->assertFalse($december->isCancelledMonth());
        $this->assertFalse($december->covered, 'Still charged: the next month is billed as usual');
    }

    public function test_a_payment_already_made_against_the_cancelled_bill_becomes_credit(): void
    {
        PaymentFactory::new()->create(['customer_id' => $this->customer->id, 'amount' => 2500, 'frequency' => 'monthly', 'verification_status' => 'verified']);
        $this->recalculate('2026-12');
        $this->recalculate('2027-01');

        $cancellation = $this->askAsSomeoneElse(['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Starts in January']);

        $this->actAs('admin');
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertSessionHas('success');

        $this->assertMoney('2500', $this->bill('2026-12')->credit, 'The money paid for December is kept as credit');
        $this->assertMoney('0', $this->bill('2027-01')->total_bill, "That credit pays January's bill");
        $this->assertSame(1, Payment::query()->where('customer_id', $this->customer->id)->count());
    }

    public function test_whoever_asked_cannot_approve_it(): void
    {
        $user = $this->actAs('admin');
        $this->post("/customers/{$this->customer->uuid}/bill-cancellations", ['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Mistake'])
            ->assertSessionHasNoErrors();

        $cancellation = BillCancellation::query()->where('customer_id', $this->customer->id)->sole();
        $this->assertSame($user->id, $cancellation->requested_by);

        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertForbidden();
        $this->assertMoney('2500', $this->bill('2026-12')->bill, 'Nothing changes until someone else approves');
    }

    public function test_the_owner_may_approve_their_own_request(): void
    {
        $this->actAs('super');
        $this->post("/customers/{$this->customer->uuid}/bill-cancellations", ['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Mistake']);

        $cancellation = BillCancellation::query()->where('customer_id', $this->customer->id)->sole();
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertSessionHas('success');

        $this->assertSame(BillCancellation::STATUS_APPROVED, $cancellation->fresh()->status);
    }

    public function test_above_the_threshold_a_second_approver_is_needed(): void
    {
        Company::query()->firstOrFail()->update(['arrears_second_approval_threshold' => 2000]);
        Company::forgetCache();

        $cancellation = $this->askAsSomeoneElse(['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Mistake']);

        $user = $this->actAs('admin');
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertSessionHas('success');

        $cancellation->refresh();
        $this->assertSame(BillCancellation::STATUS_PENDING_SECOND_APPROVAL, $cancellation->status);
        $this->assertSame($user->id, $cancellation->approved_by);
        $this->assertMoney('2500', $this->bill('2026-12')->bill, 'Nothing changes after the first approval');

        // The first approver cannot also give the second.
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertForbidden();

        $cancellation->update(['approved_by' => self::SOMEONE_ELSE + 1]);
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertSessionHas('success');

        $this->assertSame(BillCancellation::STATUS_APPROVED, $cancellation->fresh()->status);
        $this->assertMoney('0', $this->bill('2026-12')->bill);
    }

    public function test_a_rejected_cancellation_changes_nothing(): void
    {
        $cancellation = $this->askAsSomeoneElse(['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Mistake']);

        $this->actAs('admin');
        $this->post("/bill-cancellations/{$cancellation->uuid}/reject", ['reason' => 'The bill was right'])->assertSessionHas('success');

        $cancellation->refresh();
        $this->assertSame(BillCancellation::STATUS_REJECTED, $cancellation->status);
        $this->assertSame('The bill was right', $cancellation->rejection_reason);
        $this->assertMoney('2500', $this->bill('2026-12')->bill);
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertForbidden();
    }

    public function test_a_closed_month_cannot_be_cancelled(): void
    {
        $this->actAs('admin');
        $this->post("/customers/{$this->customer->uuid}/bill-cancellations", ['type' => 'full', 'from_period' => '2026-11', 'to_period' => '2026-12', 'reason' => 'Mistake'])
            ->assertSessionHasErrors('from_period');
    }

    public function test_a_month_closed_while_waiting_cannot_be_approved(): void
    {
        $cancellation = $this->askAsSomeoneElse(['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Mistake']);

        $this->travelTo(Carbon::parse('2027-01-05 09:00', 'Africa/Lagos'));
        $this->actAs('admin');
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertSessionHas('error');

        $this->assertSame(BillCancellation::STATUS_PENDING_APPROVAL, $cancellation->fresh()->status);
    }

    public function test_months_already_cancelled_or_asked_for_cannot_be_asked_again(): void
    {
        BillCancellationFactory::new()->pending()->create(['customer_id' => $this->customer->id, 'from_period' => '2026-12', 'to_period' => '2027-01']);

        $this->actAs('admin');
        $this->post("/customers/{$this->customer->uuid}/bill-cancellations", ['type' => 'partial', 'from_period' => '2027-01', 'amount' => '500', 'reason' => 'Mistake'])
            ->assertSessionHasErrors('from_period');
    }

    public function test_a_month_with_nothing_charged_has_no_bill_to_cancel(): void
    {
        FreeMonthGrantFactory::new()->create(['customer_id' => $this->customer->id, 'start_period' => '2027-03', 'months' => 1]);

        $this->actAs('admin');
        $this->post("/customers/{$this->customer->uuid}/bill-cancellations", ['type' => 'full', 'from_period' => '2027-03', 'to_period' => '2027-03', 'reason' => 'Mistake'])
            ->assertSessionHasErrors('from_period');
    }

    public function test_a_partial_cancellation_needs_an_amount_and_a_reason_is_required(): void
    {
        $this->actAs('admin');
        $this->post("/customers/{$this->customer->uuid}/bill-cancellations", ['type' => 'partial', 'from_period' => '2026-12', 'reason' => ''])
            ->assertSessionHasErrors(['amount', 'reason']);
    }

    public function test_only_roles_allowed_to_cancel_bills_can(): void
    {
        $this->actAs('worker');
        $this->post("/customers/{$this->customer->uuid}/bill-cancellations", ['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Mistake'])
            ->assertForbidden();
        $this->get('/bill-cancellations')->assertForbidden();

        // A manager asks but does not approve.
        $cancellation = $this->askAsSomeoneElse(['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Mistake']);
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve")->assertForbidden();
    }

    public function test_the_approvals_page_lists_what_waits(): void
    {
        $this->askAsSomeoneElse(['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Mistake']);

        $this->actAs('admin');
        $this->get('/bill-cancellations')->assertOk()
            ->assertInertia(fn ($page) => $page->component('BillCancellations/Index')
                ->where('status', 'open')
                ->where('cancellations.data.0.customer.name', $this->customer->name)
                ->where('cancellations.data.0.billed_from', '2027-01')
                ->where('cancellations.data.0.can_decide', true));
    }

    public function test_the_customer_page_offers_the_open_months(): void
    {
        $this->actAs('admin');
        $this->get("/customers/{$this->customer->uuid}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('customer.bill_cancellations.can_request', true)
                ->where('customer.bill_cancellations.months.0.period', '2026-12')
                ->where('customer.bill_cancellations.months.0.charge', '2500.00')
                ->where('customer.bill_cancellations.months.0.generated', true));

        $this->actAs('worker');
        $this->get("/customers/{$this->customer->uuid}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('customer.bill_cancellations', null));
    }

    public function test_a_corrected_bill_goes_back_on_the_send_list_with_a_corrected_message(): void
    {
        $this->customer->update(['phone' => '677123456']);
        $december = $this->bill('2026-12');
        app(SendQueueService::class)->recordBillSent($december, null, 'whatsapp', '237677123456');

        $cancellation = $this->askAsSomeoneElse(['type' => 'full', 'from_period' => '2026-12', 'to_period' => '2026-12', 'reason' => 'Starts in January']);
        $this->actAs('admin');
        $this->post("/bill-cancellations/{$cancellation->uuid}/approve");

        $december = $this->bill('2026-12');
        $this->assertTrue($december->needs_resend);

        $message = (string) app(BillNotificationService::class)->composeMessage($this->customer->fresh(), $december);
        $this->assertStringContainsString('corrected', $message);
        $this->assertStringContainsString('nothing to pay', $message);

        app(SendQueueService::class)->recordBillSent($december, null, 'whatsapp', '237677123456');
        $this->assertFalse($december->fresh()->needs_resend, 'Sent again: off the list');
    }
}
