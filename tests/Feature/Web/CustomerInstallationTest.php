<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\ArrearsAdjustment;
use App\Models\CommandRun;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerCharge;
use App\Models\FreeMonthGrant;
use App\Models\InstallationOffer;
use App\Models\Manuscript;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\Role;
use App\Models\Service;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\Voucher;
use App\Models\Zone;
use App\Services\CashAlertService;
use App\Services\CustomerManuscriptRecalculationService;
use Database\Factories\BranchFactory;
use Database\Factories\CustomerFactory;
use Database\Factories\InstallationOfferFactory;
use Database\Factories\ZoneFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * Adding a customer with their installation and first payment, and what
 * follows (docs/plans/installation-and-promotions.md, phase 2): the owner's
 * worked examples (a), (c), (d), the approvals beyond an offer (D8), the
 * compensation grant (D12) and the installation refund through a bon (D9).
 *
 * Two real people for maker ≠ checker: the seeded owner (kelvin, role
 * switched per test) and the seeded admin (patience).
 */
class CustomerInstallationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    private Zone $zone;

    private Service $tv;

    private Service $internet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();
        $this->zone = ZoneFactory::new()->create();
        $this->tv = Service::query()->where('slug', 'tv')->firstOrFail();
        $this->tv->update(['price' => 2500]);
        $this->internet = Service::query()->where('slug', 'internet')->firstOrFail();
        $this->internet->update(['price' => 2500, 'active' => true]);
        // These tests follow compensation through approval; the yearly
        // allowance without approval is covered in CompensationTest.
        Company::query()->firstOrFail()->update(['compensation_months_without_approval' => 0]);
        Company::forgetCache();
    }

    private function actAs(string $email, string $role): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        TenantUser::query()->where('user_id', $user->id)->update(['role' => $role, 'branch_id' => null]);
        $this->actingAs($user);

        return $user;
    }

    private function manager(): User
    {
        return $this->actAs('kelvin@shalomtech.dev', 'manager');
    }

    private function admin(): User
    {
        return $this->actAs('patience@shalomtech.dev', 'admin');
    }

    /**
     * @param  array<string, int>  $months  service slug => free months
     */
    private function offer(string $fee = '10000', array $months = ['tv' => 2]): InstallationOffer
    {
        $offer = InstallationOfferFactory::new()->create(['fee' => $fee]);

        foreach ($months as $slug => $count) {
            $offer->serviceMonths()->create(['service_id' => Service::query()->where('slug', $slug)->value('id'), 'free_months' => $count]);
        }

        return $offer;
    }

    /**
     * @param  list<Service>|null  $services
     * @return array<string, mixed>
     */
    private function form(array $installation = [], ?array $services = null, string $name = 'New Installation Customer'): array
    {
        return [
            'zone_uuid' => $this->zone->uuid,
            'name' => $name,
            'phone' => '677'.random_int(100000, 999999),
            'services' => array_map(fn (Service $service): array => ['service_uuid' => $service->uuid, 'price' => '2500'], $services ?? [$this->tv]),
            'method' => 'cash',
            ...$installation,
        ];
    }

    private function created(string $name = 'New Installation Customer'): Customer
    {
        return Customer::query()->where('name', mb_strtoupper($name))->latest('id')->firstOrFail();
    }

    private function bill(Customer $customer, string $period): Manuscript
    {
        return app(CustomerManuscriptRecalculationService::class)->recalculateOne($customer->fresh(), $period, trigger: 'test');
    }

    /**
     * One service's choice on the form (D15): free months from a month, and
     * months paid upfront after them.
     *
     * @return array{service_uuid: string, free_from: ?string, free_months: int, paid_months: int}
     */
    private function plan(Service $service, int $free = 0, int $paid = 0, ?string $from = '2026-10'): array
    {
        return ['service_uuid' => $service->uuid, 'free_from' => $free > 0 ? $from : null, 'free_months' => $free, 'paid_months' => $paid];
    }

    public function test_a_late_registration_counts_free_months_from_the_real_connection(): void
    {
        // Connected 12 Aug, registered 10 Oct with 3 free months: Aug–Oct
        // are free (Aug and Sep already passed), so the first bill is Nov.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();

        $this->post('/customers', $this->form([
            'connected_on' => '2026-08-12',
            'service_plans' => [$this->plan($this->tv, free: 3, from: '2026-08')],
        ]))->assertSessionHasErrors('installation_reason');

        $this->post('/customers', $this->form([
            'connected_on' => '2026-08-12',
            'installation_reason' => 'The agent connected him in August and forgot to register him',
            'customer_says_paid_amount' => 0,
            'service_plans' => [$this->plan($this->tv, free: 3, from: '2026-08')],
        ]))->assertSessionHasNoErrors();

        $customer = $this->created();
        $this->assertSame('2026-08-12', $customer->connected_on->toDateString());
        $this->assertSame('2026-10', $customer->billing_starts_period, 'closed months are never written');

        $grant = FreeMonthGrant::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame('2026-08', $grant->start_period, 'counted from the connection, not moved to now');
        $this->assertSame(3, $grant->months);

        $this->assertSame('0.00', (string) $this->bill($customer, '2026-10')->total_bill, 'October is the last free month');
        $this->assertSame('2500.00', (string) $this->bill($customer, '2026-11')->bill, 'the first bill');
    }

    public function test_a_late_registration_shows_the_months_not_billed(): void
    {
        // Connected in August with one free month: September passed unbilled.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();

        $preview = $this->postJson('/customers/installation-preview', $this->form([
            'connected_on' => '2026-08-12',
            'service_plans' => [$this->plan($this->tv, free: 1, from: '2026-08')],
        ]))->assertOk()->json();

        $this->assertTrue($preview['late'], 'The preview works before the reason is typed.');
        $this->assertSame('2026-08', $preview['connection_month']);
        $this->assertSame('2026-10', $preview['first_bill']);
        $tv = collect($preview['services'])->firstWhere('service_uuid', $this->tv->uuid);
        $this->assertSame(['2026-08', '2026-08'], [$tv['free_from'], $tv['free_until']]);
        $this->assertSame(['2026-09', '2026-09'], [$tv['not_billed_from'], $tv['not_billed_until']]);
        $this->assertStringContainsString('not billed Sep', $preview['line']);
    }

    public function test_the_months_not_billed_can_be_charged_as_old_debt(): void
    {
        // Connected in August with one free month: September passed unbilled.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $customer = $this->lateCustomer(freeMonths: 1);

        $this->admin();
        $this->get("/customers/{$customer->uuid}")->assertInertia(fn (Assert $page) => $page
            ->where('customer.installation.late.missed_months', 1)
            ->where('customer.installation.late.missed_amount', '2500.00')
            ->where('customer.installation.late.can_charge', true));

        $this->post("/customers/{$customer->uuid}/late-registration/charge", ['scope' => 'missed', 'amount' => 2500, 'note' => 'He knew he was not registered'])
            ->assertSessionHasNoErrors();
        $adjustment = ArrearsAdjustment::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame('late_registration', $adjustment->reason_category);
        $this->assertSame('2026-10', $adjustment->target_period, 'on the current bill');
        $this->assertSame('pending', $adjustment->status, 'another approver confirms it');

        // Asked once only.
        $this->post("/customers/{$customer->uuid}/late-registration/charge", ['scope' => 'missed', 'amount' => 2500, 'note' => 'Again'])->assertSessionHasErrors('amount');

        $this->manager();
        $this->post("/arrears-adjustments/{$adjustment->uuid}/approve")->assertSessionHasNoErrors();
        $october = Manuscript::query()->where('customer_id', $customer->id)->where('period', '2026-10')->firstOrFail();
        $this->assertSame('2500.00', (string) $october->bill, 'October is billed as usual…');
        $this->assertSame('2500.00', (string) $october->total_arrears, '…plus the 2,500 for September (the first bill itself is not owed twice).');
        $this->assertSame('5000.00', (string) $october->total_bill);
    }

    public function test_charging_every_month_since_connection_ends_the_free_months(): void
    {
        // Connected in August with 3 free months (Aug–Oct): nothing was
        // missed, but the admin decides there are no free months at all.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $customer = $this->lateCustomer(freeMonths: 3);

        $this->admin();
        $this->get("/customers/{$customer->uuid}")->assertInertia(fn (Assert $page) => $page
            ->where('customer.installation.late.missed_months', 0)
            ->where('customer.installation.late.all_amount', '5000.00')
            ->where('customer.installation.late.free_months_running', true));
        $this->post("/customers/{$customer->uuid}/late-registration/charge", ['scope' => 'all', 'amount' => 5000, 'note' => 'No free months were authorised'])
            ->assertSessionHasNoErrors();

        $grant = FreeMonthGrant::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame(3, $grant->months, 'Nothing changes before approval.');

        $this->manager();
        $this->post('/arrears-adjustments/'.ArrearsAdjustment::query()->where('customer_id', $customer->id)->value('uuid').'/approve')->assertSessionHasNoErrors();

        $this->assertSame(2, $grant->fresh()->months, 'Aug–Sep used; October is no longer free.');
        $october = Manuscript::query()->where('customer_id', $customer->id)->where('period', '2026-10')->firstOrFail();
        $this->assertSame('2500.00', (string) $october->bill, 'October is billed now…');
        $this->assertSame('5000.00', (string) $october->total_arrears, '…plus Aug–Sep (5,000) as old debt.');
        $this->assertSame('7500.00', (string) $october->total_bill);
    }

    /**
     * Corrections (owner, 2026-10-28): the connection date moves the free
     * months with it, and the registration month undoes the late registration.
     */
    public function test_correcting_the_connection_date_moves_the_free_months_and_can_undo_it(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $customer = $this->lateCustomer(freeMonths: 1);
        $this->manager();

        $this->patch("/customers/{$customer->uuid}/late-registration", ['connected_on' => '2026-09-05'])->assertSessionHasErrors('reason');
        $this->patch("/customers/{$customer->uuid}/late-registration", ['connected_on' => '2026-11-01', 'reason' => 'x'])->assertSessionHasErrors('connected_on');

        $this->patch("/customers/{$customer->uuid}/late-registration", ['connected_on' => '2026-09-05', 'reason' => 'Wrong month typed'])->assertSessionHasNoErrors();
        $this->assertSame(['2026-09-05', 'Wrong month typed'], [$customer->fresh()->connected_on->toDateString(), $customer->fresh()->late_registration_reason]);
        $this->assertSame('2026-09', FreeMonthGrant::query()->where('customer_id', $customer->id)->sole()->start_period, 'The free month moved with the connection.');

        // Connected in the month they were registered: not a late registration at all.
        $this->patch("/customers/{$customer->uuid}/late-registration", ['connected_on' => '2026-10-02'])->assertSessionHasNoErrors();
        $this->assertNull($customer->fresh()->late_registration_reason);
        $this->assertSame('2026-10', FreeMonthGrant::query()->where('customer_id', $customer->id)->sole()->start_period);
        $this->get("/customers/{$customer->uuid}")->assertInertia(fn (Assert $page) => $page->where('customer.installation.late', null));
    }

    public function test_money_the_customer_says_they_paid_stays_on_the_alerts_until_a_manager_settles_it(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $customer = $this->lateCustomer(freeMonths: 1);
        $customer->forceFill([
            'customer_says_paid_amount' => 5000,
            'customer_says_paid_to' => 'The technician',
            'connected_by_user_id' => User::query()->where('email', 'kelvin@shalomtech.dev')->value('id'),
        ])->save();
        $alert = fn () => collect(app(CashAlertService::class)->alerts())->firstWhere('key', 'late_registration_paid_someone');
        $this->assertNotNull($alert());

        // Not whoever connected the customer.
        $this->manager();
        $this->post("/customers/{$customer->uuid}/late-registration/says-paid", ['outcome' => 'written_off', 'note' => 'Lost'])->assertSessionHasErrors('outcome');

        $this->admin();
        $this->get("/customers/{$customer->uuid}")->assertInertia(fn (Assert $page) => $page->where('customer.installation.late.can_settle_says_paid', true));
        $this->post("/customers/{$customer->uuid}/late-registration/says-paid", ['outcome' => 'found', 'note' => 'Handed in on RM-000123'])->assertSessionHas('success');

        $this->assertNull($alert(), 'Settled — it leaves the alerts.');
        $this->get("/customers/{$customer->uuid}")->assertInertia(fn (Assert $page) => $page->where('customer.installation.late.says_paid_settled.outcome', 'found'));
    }

    public function test_a_waiting_charge_is_withdrawn_by_whoever_asked_and_blocks_corrections(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $customer = $this->lateCustomer(freeMonths: 1);
        $this->admin();
        $this->post("/customers/{$customer->uuid}/late-registration/charge", ['scope' => 'missed', 'amount' => 2500, 'note' => 'He knew'])->assertSessionHasNoErrors();

        $this->patch("/customers/{$customer->uuid}/late-registration", ['connected_on' => '2026-09-05', 'reason' => 'x'])->assertSessionHasErrors('connected_on');

        $this->manager();
        $this->post("/customers/{$customer->uuid}/late-registration/withdraw")->assertSessionHasErrors('charge');

        $this->admin();
        $this->post("/customers/{$customer->uuid}/late-registration/withdraw")->assertSessionHasNoErrors();
        $this->assertSame('rejected', ArrearsAdjustment::query()->where('customer_id', $customer->id)->sole()->status);
        $this->get("/customers/{$customer->uuid}")->assertInertia(fn (Assert $page) => $page->where('customer.installation.late.can_charge', true));
    }

    public function test_reversing_an_approved_charge_credits_it_and_gives_the_free_months_back(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $customer = $this->lateCustomer(freeMonths: 3);
        $october = fn (): Manuscript => Manuscript::query()->where('customer_id', $customer->id)->where('period', '2026-10')->firstOrFail();

        $this->admin();
        $this->post("/customers/{$customer->uuid}/late-registration/charge", ['scope' => 'all', 'amount' => 5000, 'note' => 'No free months were authorised'])->assertSessionHasNoErrors();
        $this->manager();
        $this->post('/arrears-adjustments/'.ArrearsAdjustment::query()->where('customer_id', $customer->id)->value('uuid').'/approve')->assertSessionHasNoErrors();
        $this->assertSame(2, FreeMonthGrant::query()->where('customer_id', $customer->id)->sole()->months);

        $this->admin();
        $this->post("/customers/{$customer->uuid}/late-registration/reverse", ['note' => 'The free months were promised in writing'])->assertSessionHasNoErrors();
        $reversal = ArrearsAdjustment::query()->where('customer_id', $customer->id)->where('reason_category', 'late_registration_reversal')->sole();
        $this->assertSame(['decrease', '5000.00', 'pending'], [$reversal->direction, (string) $reversal->amount, $reversal->status]);
        $this->post("/customers/{$customer->uuid}/late-registration/reverse", ['note' => 'Again'])->assertSessionHasErrors('charge');

        $this->manager();
        $this->post("/arrears-adjustments/{$reversal->uuid}/approve")->assertSessionHasNoErrors();

        // A credit this size takes a second approver, like any other.
        if ($reversal->fresh()->status === 'pending_second_approval') {
            $this->actAs('terence@shalomtech.dev', 'super');
            $this->post("/arrears-adjustments/{$reversal->uuid}/approve")->assertSessionHasNoErrors();
        }

        $this->assertSame('approved', $reversal->fresh()->status);
        $grant = FreeMonthGrant::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame([3, FreeMonthGrant::STATUS_APPROVED, null], [$grant->months, $grant->status, $grant->cancelled_at], 'The free months are back.');
        $this->assertSame(['0.00', '0.00'], [(string) $october()->total_bill, (string) $october()->total_arrears], 'October is free again and the 5,000 is credited back: nothing owed.');
        $this->get("/customers/{$customer->uuid}")->assertInertia(fn (Assert $page) => $page
            ->where('customer.installation.late.charge.reversed', true)
            ->where('customer.installation.late.can_charge', true));
    }

    public function test_only_an_arrears_approver_charges_late_months(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $customer = $this->lateCustomer(freeMonths: 1);

        $this->actAs('kelvin@shalomtech.dev', 'agent');
        $this->post("/customers/{$customer->uuid}/late-registration/charge", ['scope' => 'missed', 'amount' => 2500, 'note' => 'x y z'])->assertForbidden();
    }

    public function test_a_new_customer_cannot_start_with_old_debt_typed_in(): void
    {
        // It would land on the first bill with no approval.
        $this->manager();

        $this->post('/customers', $this->form(['others' => 5000]))->assertSessionHasErrors('others');
        $this->post('/customers', $this->form(['others' => 0]))->assertSessionHasNoErrors();
    }

    public function test_an_archived_or_other_branch_customer_is_flagged_as_a_possible_duplicate(): void
    {
        // An old customer — maybe an old debtor — coming back as "new" for a promotion.
        $this->manager();
        $archived = CustomerFactory::new()->create(['zone_id' => $this->zone->id, 'name' => 'OLD DEBTOR', 'phone' => '677111222']);
        $archived->delete();
        $elsewhere = CustomerFactory::new()->create(['zone_id' => ZoneFactory::new()->create(['branch_id' => BranchFactory::new()->create()->id])->id, 'phone' => '677333444']);

        $byPhone = fn (string $phone): array => collect($this->postJson('/customers/installation-preview', [...$this->form(), 'name' => 'Someone', 'phone' => $phone])
            ->assertOk()->json('duplicates'))->keyBy('uuid')->all();

        $this->assertSame('archived', $byPhone('677111222')[$archived->uuid]['status']);
        $this->assertFalse($byPhone('677111222')[$archived->uuid]['openable']);
        $this->assertArrayHasKey($elsewhere->uuid, $byPhone('+237 677 333 444'));
    }

    public function test_a_late_registration_records_who_connected_and_what_the_customer_says_they_paid(): void
    {
        // For auditing "connected, cash pocketed, registered late".
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $agent = User::query()->where('email', 'terence@shalomtech.dev')->firstOrFail();
        $this->manager();
        $late = fn (array $extra): array => $this->form([
            'connected_on' => '2026-08-12',
            'installation_reason' => 'Agent forgot',
            'connected_by_uuid' => $agent->uuid,
            'service_plans' => [$this->plan($this->tv, free: 1, from: '2026-08')],
            ...$extra,
        ]);

        // The reason is required; what the customer says they paid, and to whom, is optional.
        $this->post('/customers', $late(['installation_reason' => '']))->assertSessionHasErrors('installation_reason');
        $this->post('/customers', $late(['name' => 'Not Asked Customer']))->assertSessionHasNoErrors();
        $this->assertNull($this->created('Not Asked Customer')->customer_says_paid_amount, 'blank = not asked');
        $this->post('/customers', $late(['customer_says_paid_amount' => 10000, 'customer_says_paid_to' => 'Terence, the agent']))->assertSessionHasNoErrors();

        $customer = $this->created();
        $this->assertSame($agent->id, $customer->connected_by_user_id);
        $this->assertSame('10000.00', (string) $customer->customer_says_paid_amount);
        $this->assertSame('Agent forgot', $customer->late_registration_reason);

        // The office is warned, and the report shows it against the agent.
        $this->admin();
        $this->assertSame(1, app(CashAlertService::class)->counts()['late_registration_paid_someone'] ?? 0);
        $this->get('/late-registrations')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('LateRegistrations/Index')
            ->where('rows.0.connected_by', $agent->name)
            ->where('rows.0.days_late', 59)
            ->where('rows.0.not_billed_amount', '2500.00')
            ->where('by_connector.0.says_paid_someone', 1));
    }

    public function test_the_late_registration_report_is_for_auditors(): void
    {
        $this->actAs('kelvin@shalomtech.dev', 'agent');
        $this->get('/late-registrations')->assertForbidden();
    }

    /** Registered by the manager on 10 Oct; connected 12 Aug, free months from August. */
    private function lateCustomer(int $freeMonths): Customer
    {
        $this->manager();
        $this->post('/customers', $this->form([
            'connected_on' => '2026-08-12',
            'installation_reason' => 'Connected in August, registered only now',
            'customer_says_paid_amount' => 0,
            'service_plans' => [$this->plan($this->tv, free: $freeMonths, from: '2026-08')],
        ]))->assertSessionHasNoErrors();

        return $this->created();
    }

    public function test_approving_late_free_months_keeps_their_start(): void
    {
        // The fee isn't paid, so the free months wait for approval; approving
        // them a month later must not move them forward and give the used ones back.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $this->post('/customers', $this->form([
            'installation_fee' => '10000',
            'installation_paid' => '0',
            'installation_reason' => 'Promised by the agent',
            'service_plans' => [$this->plan($this->tv, free: 2, from: '2026-10')],
        ]))->assertSessionHasNoErrors();
        $grant = FreeMonthGrant::query()->where('customer_id', $this->created()->id)->sole();
        $this->assertSame(FreeMonthGrant::STATUS_PENDING_APPROVAL, $grant->status);

        $this->travelTo(Carbon::parse('2026-11-20 09:00', 'Africa/Lagos'));
        $this->admin();
        $this->post("/free-months/{$grant->uuid}/approve")->assertSessionHasNoErrors();

        $this->assertSame('2026-10', $grant->fresh()->start_period);
    }

    public function test_example_a_free_months_then_months_paid_upfront_then_billed(): void
    {
        // TV 2,500, installed 10 Oct, fee paid in full: Oct–Nov free (the
        // installation month + one more), 3 months paid upfront (Dec–Feb),
        // first billed month March.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $offer = $this->offer();

        $this->post('/customers', $this->form([
            'installation_offer_uuid' => $offer->uuid,
            'installation_paid' => '10000',
            'service_plans' => [$this->plan($this->tv, free: 2, paid: 3)],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $customer = $this->created();
        $this->assertSame('2026-10-10', $customer->connected_on->toDateString());
        $this->assertSame('2026-10', $customer->billing_starts_period, 'the installation month');

        $charge = CustomerCharge::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame(CustomerCharge::STATUS_PAID, $charge->status);
        $this->assertSame($offer->id, $charge->installation_offer_id);

        $grant = FreeMonthGrant::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame(FreeMonthGrant::STATUS_APPROVED, $grant->status, 'fully paid, within the offer: no approval needed');
        $this->assertSame('2026-10', $grant->start_period);
        $this->assertSame(2, $grant->months);

        $payments = Payment::query()->where('customer_id', $customer->id)->orderBy('id')->get();
        $this->assertCount(2, $payments);
        $this->assertSame('7500.00', (string) $payments[0]->amount, 'months paid upfront at the service price');
        $this->assertEquals([['service_id' => $this->tv->id, 'months' => 3, 'rate' => '2500.00']], $payments[0]->service_months);
        $this->assertSame([Payment::PURPOSE_INSTALLATION, '10000.00'], [$payments[1]->purpose, (string) $payments[1]->amount]);

        // A receipt per payment; the installation receipt carries each
        // service's free and paid periods and first billed month (D11).
        $this->assertSame(2, PaymentReceipt::query()->whereIn('payment_id', $payments->pluck('id'))->count());
        $installation = PaymentReceipt::query()->where('payment_id', $payments[1]->id)->sole()->snapshot['installation'];
        $this->assertEquals(['service' => 'TV Service', 'free' => 'Oct–Nov 2026', 'paid' => 'Dec 2026–Feb 2027', 'first_billed' => 'Mar 2027'], $installation['services'][0]);
        $this->assertSame('2027-03', $installation['first_bill']);

        $this->get("/customers/{$customer->uuid}")->assertOk()->assertInertia(fn ($page) => $page
            ->where('customer.coverage.label', 'TV Service: free Oct–Nov 2026, paid Dec 2026–Feb 2027, billed from Mar 2027')
            ->where('customer.installation.applicable', true));

        foreach (['2026-10', '2026-11', '2026-12', '2027-01', '2027-02'] as $period) {
            $this->assertSame('0.00', (string) $this->bill($customer, $period)->total_bill, "{$period}: nothing to pay");
        }

        $march = $this->bill($customer, '2027-03');
        $this->assertSame('2500.00', (string) $march->bill, 'first billed month March');
        $this->assertSame('2500.00', (string) $march->total_bill, 'first month after free and paid months: the bill once, nothing owed (owner, 2026-10-26)');
    }

    public function test_the_preview_shows_each_service_timeline_and_what_to_collect(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $offer = $this->offer();

        $this->postJson('/customers/installation-preview', $this->form([
            'installation_offer_uuid' => $offer->uuid,
            'installation_paid' => '10000',
            'service_plans' => [$this->plan($this->tv, free: 2, paid: 3)],
        ]))->assertOk()
            ->assertJsonPath('collect_now', '17500.00')
            ->assertJsonPath('upfront_amount', '7500.00')
            ->assertJsonPath('installation_month', '2026-10')
            ->assertJsonPath('first_bill', '2027-03')
            ->assertJsonPath('services.0.paid_until', '2027-02')
            ->assertJsonPath('line', 'Collect now: 17,500 · TV Service: free Oct–Nov 2026, paid Dec 2026–Feb 2027, billed from Mar 2027');
    }

    public function test_example_b_per_service_free_and_paid_months(): void
    {
        // TV free Oct–Nov + 1 paid, Internet free Oct + 2 paid: 7,500 upfront,
        // both billed from January.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();

        $this->postJson('/customers/installation-preview', $this->form([
            'service_plans' => [$this->plan($this->tv, free: 2, paid: 1), $this->plan($this->internet, free: 1, paid: 2)],
        ], [$this->tv, $this->internet]))->assertOk()
            ->assertJsonPath('upfront_amount', '7500.00')
            ->assertJsonPath('collect_now', '7500.00')
            ->assertJsonPath('first_bill', '2027-01')
            ->assertJsonPath('services.0.paid_from', '2026-12')
            ->assertJsonPath('services.1.paid_from', '2026-11')
            ->assertJsonPath('services.1.paid_until', '2026-12');
    }

    public function test_the_installation_month_can_be_unticked_and_is_then_billed(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();

        $this->postJson('/customers/installation-preview', $this->form([
            'service_plans' => [$this->plan($this->tv, free: 1, from: '2026-11')],
        ]))->assertOk()->assertJsonPath('services.0.first_billed', '2026-10');

        $this->postJson('/customers/installation-preview', $this->form([
            'service_plans' => [$this->plan($this->tv, free: 1, from: '2026-09')],
        ]))->assertStatus(422);
    }

    public function test_example_c_free_months_without_the_installation_fully_paid_need_approval(): void
    {
        // D17: 6,000 of 10,000 paid at registration — the free months wait
        // for an admin/owner; meanwhile the customer is billed.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $offer = $this->offer();
        $form = ['installation_offer_uuid' => $offer->uuid, 'installation_paid' => '6000', 'service_plans' => [$this->plan($this->tv, free: 2)]];

        $this->post('/customers', $this->form($form))->assertSessionHasErrors('installation_reason');
        $this->post('/customers', $this->form([...$form, 'installation_reason' => 'Pays the rest on Friday']))->assertSessionHasNoErrors();

        $customer = $this->created();
        $grant = FreeMonthGrant::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame(FreeMonthGrant::STATUS_PENDING_APPROVAL, $grant->status);
        $this->assertSame('2500.00', (string) $this->bill($customer, '2026-10')->bill, 'billed while waiting');

        // Paying the rest later does not start them by itself (D17).
        $charge = CustomerCharge::query()->where('customer_id', $customer->id)->sole();
        $this->post("/installation-charges/{$charge->uuid}/payments", ['amount' => 4000, 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame(FreeMonthGrant::STATUS_PENDING_APPROVAL, $grant->fresh()->status);

        $this->post("/free-months/{$grant->uuid}/approve")->assertForbidden();
        $this->admin();
        $this->post("/free-months/{$grant->uuid}/approve")->assertSessionHasNoErrors();

        $this->assertSame('2026-10', $grant->fresh()->start_period, 'from the month chosen');
        $this->assertSame('0.00', (string) $this->bill($customer, '2026-10')->bill, 'October now free');
    }

    public function test_example_d_a_customer_added_after_next_months_bills_were_published_gets_every_month(): void
    {
        $this->travelTo(Carbon::parse('2026-10-28 09:00', 'Africa/Lagos'));
        foreach (['2026-10', '2026-11'] as $period) {
            CommandRun::query()->create(['command' => 'manuscript:calculate', 'period' => $period, 'ran_at' => now(), 'status' => 'published', 'published_at' => now()]);
        }
        $this->manager();

        $this->post('/customers', $this->form(['service_plans' => [$this->plan($this->tv, free: 1)]], name: 'Late Promo Customer'))->assertSessionHasNoErrors();
        $this->post('/customers', $this->form(name: 'Late Plain Customer'))->assertSessionHasNoErrors();

        $promo = $this->created('Late Promo Customer');
        $row = fn (Customer $customer, string $period) => Manuscript::query()->where('customer_id', $customer->id)->where('period', $period)->sole();

        $this->assertSame('0.00', (string) $row($promo, '2026-10')->total_bill, 'installation month free');
        $this->assertSame('2500.00', (string) $row($promo, '2026-11')->bill, 'November billed — not skipped');

        $plain = $this->created('Late Plain Customer');
        $this->assertSame('2500.00', (string) $row($plain, '2026-10')->bill, 'installation month billed');
        $this->assertSame('2500.00', (string) $row($plain, '2026-11')->bill);
    }

    public function test_a_fee_below_the_offer_waits_for_someone_elses_approval(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $offer = $this->offer();

        $form = ['installation_offer_uuid' => $offer->uuid, 'installation_fee' => '5000', 'installation_paid' => '5000'];
        $this->post('/customers', $this->form($form))->assertSessionHasErrors('installation_reason');
        $this->post('/customers', $this->form([...$form, 'installation_reason' => 'Neighbour of the zone chief']))->assertSessionHasNoErrors();

        $charge = CustomerCharge::query()->where('customer_id', $this->created()->id)->sole();
        $this->assertSame(CustomerCharge::DECISION_PENDING, $charge->approval_status);
        $this->assertSame(CustomerCharge::STATUS_OPEN, $charge->status, 'not settled until the lower fee is approved');

        $this->post("/installation-charges/{$charge->uuid}/fee/approve")->assertForbidden();

        $this->admin();
        $this->post("/installation-charges/{$charge->uuid}/fee/approve")->assertSessionHasNoErrors();
        $this->assertSame(CustomerCharge::STATUS_PAID, $charge->fresh()->status);
    }

    public function test_rejecting_a_lower_fee_puts_the_offer_fee_back(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $offer = $this->offer();

        $this->post('/customers', $this->form([
            'installation_offer_uuid' => $offer->uuid,
            'installation_fee' => '5000',
            'installation_reason' => 'Asked for a discount',
        ]))->assertSessionHasNoErrors();

        $charge = CustomerCharge::query()->where('customer_id', $this->created()->id)->sole();

        $this->admin();
        $this->post("/installation-charges/{$charge->uuid}/fee/reject", ['reason' => 'No discounts this month'])->assertSessionHasNoErrors();

        $this->assertSame('10000.00', (string) $charge->fresh()->amount);
        $this->assertSame(CustomerCharge::DECISION_REJECTED, $charge->fresh()->approval_status);
    }

    public function test_months_beyond_the_offer_preset_need_approval(): void
    {
        // D19: the offer ticks TV 2 free months; the user may change it, but
        // 3 is beyond the preset.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $offer = $this->offer();

        $this->post('/customers', $this->form([
            'installation_offer_uuid' => $offer->uuid,
            'installation_paid' => '10000',
            'service_plans' => [$this->plan($this->tv, free: 3)],
            'installation_reason' => 'Promised by the field agent',
        ]))->assertSessionHasNoErrors();

        $grant = FreeMonthGrant::query()->where('customer_id', $this->created()->id)->sole();
        $this->assertSame(FreeMonthGrant::STATUS_PENDING_APPROVAL, $grant->status);
        $this->assertSame(2, $grant->standard_months);

        $this->admin();
        $this->post("/free-months/{$grant->uuid}/reject", ['reason' => 'Two is the offer'])->assertSessionHasNoErrors();
        $this->assertSame(FreeMonthGrant::STATUS_REJECTED, $grant->fresh()->status);
    }

    public function test_more_than_the_company_cap_needs_an_admin_and_a_reason(): void
    {
        // D16: max 3 free months unless an admin/owner approves more.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();

        $this->post('/customers', $this->form(['service_plans' => [$this->plan($this->tv, free: 4)]]))->assertSessionHasErrors('installation_reason');
        $this->post('/customers', $this->form(['service_plans' => [$this->plan($this->tv, free: 4)], 'installation_reason' => 'Church']))->assertSessionHasNoErrors();

        $grant = FreeMonthGrant::query()->where('customer_id', $this->created()->id)->sole();
        $this->assertSame(FreeMonthGrant::STATUS_PENDING_APPROVAL, $grant->status);

        $this->admin();
        $this->post("/free-months/{$grant->uuid}/approve")->assertSessionHasNoErrors();
        $grant->refresh();
        $this->assertSame(4, $grant->months);
        $this->assertNotNull($grant->decided_by);
        $this->assertSame('Church', $grant->note, 'the reason is recorded');
    }

    public function test_a_full_waiver_and_its_free_months_both_need_approval(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $offer = $this->offer();

        $this->post('/customers', $this->form([
            'installation_offer_uuid' => $offer->uuid,
            'installation_fee' => '0',
            'service_plans' => [$this->plan($this->tv, free: 2)],
            'installation_reason' => 'Church installation',
        ]))->assertSessionHasNoErrors();

        $customer = $this->created();
        $charge = CustomerCharge::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame(CustomerCharge::WAIVER_PENDING, $charge->waiver_status);
        $grant = FreeMonthGrant::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame(FreeMonthGrant::STATUS_PENDING_APPROVAL, $grant->status);

        $this->admin();
        $this->post("/installation-charges/{$charge->uuid}/waiver/approve")->assertSessionHasNoErrors();
        $this->post("/free-months/{$grant->uuid}/approve")->assertSessionHasNoErrors();

        $this->assertSame(CustomerCharge::STATUS_WAIVED, $charge->fresh()->status);
        $this->assertSame('2026-10', $grant->fresh()->start_period);
    }

    /** A role that may add customers but not decide installations (owner, 2026-10-29: "technician"). */
    private function technician(): User
    {
        Role::query()->create(['name' => 'technician', 'label' => 'Technician', 'is_system' => false])->syncPermissions(['customers.view', 'customers.create']);

        return $this->actAs('kelvin@shalomtech.dev', 'technician');
    }

    public function test_a_technician_gives_free_months_up_to_the_company_cap_straight_away(): void
    {
        // Owner, 2026-10-29: up to the company's cap (3) without approval.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->technician();

        $this->post('/customers', $this->form(['service_plans' => [$this->plan($this->tv, free: 3)]]))->assertSessionHasNoErrors();

        $grant = FreeMonthGrant::query()->where('customer_id', $this->created()->id)->sole();
        $this->assertSame([FreeMonthGrant::STATUS_APPROVED, '2026-10', 3], [$grant->status, $grant->start_period, $grant->months]);
    }

    public function test_a_technicians_months_beyond_the_cap_are_a_request_someone_else_approves(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->technician();
        $form = ['service_plans' => [$this->plan($this->tv, free: 5)]];

        $this->post('/customers', $this->form($form))->assertSessionHasErrors(['installation_reason' => 'Give the reason for free months beyond 3 from the connection month — it needs approval.']);
        $this->post('/customers', $this->form([...$form, 'installation_reason' => 'Neighbour of the chief']))->assertSessionHasNoErrors();

        $customer = $this->created();
        $grants = FreeMonthGrant::query()->where('customer_id', $customer->id)->orderBy('id')->get();
        $this->assertSame([[FreeMonthGrant::STATUS_APPROVED, '2026-10', 3], [FreeMonthGrant::STATUS_PENDING_APPROVAL, '2027-01', 2]], $grants->map(fn (FreeMonthGrant $g): array => [$g->status, $g->start_period, $g->months])->all());
        $this->assertSame('Neighbour of the chief', $grants->last()->note);
        $this->assertSame('0.00', (string) $this->bill($customer, '2026-12')->bill, 'the first three are free now');
        $this->assertSame('2500.00', (string) $this->bill($customer, '2027-01')->bill, 'billed while the request waits');

        $this->post("/free-months/{$grants->last()->uuid}/approve")->assertForbidden();
        $this->admin();
        $this->post("/free-months/{$grants->last()->uuid}/approve")->assertSessionHasNoErrors();

        $this->assertSame('0.00', (string) $this->bill($customer, '2027-01')->bill, 'January free once approved');
        $this->assertSame('0.00', (string) $this->bill($customer, '2027-02')->bill);
    }

    public function test_a_technicians_free_months_not_starting_at_connection_all_wait_for_approval(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->technician();

        $this->post('/customers', $this->form(['service_plans' => [$this->plan($this->tv, free: 1, from: '2026-11')], 'installation_reason' => 'Away in October']))->assertSessionHasNoErrors();

        $grant = FreeMonthGrant::query()->where('customer_id', $this->created()->id)->sole();
        $this->assertSame([FreeMonthGrant::STATUS_PENDING_APPROVAL, '2026-11', 1], [$grant->status, $grant->start_period, $grant->months]);
    }

    public function test_a_technician_cannot_set_a_promotion_or_fee_and_is_told_why(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->technician();

        $this->post('/customers', $this->form(['installation_fee' => '10000']))
            ->assertSessionHasErrors(['installation_offer_uuid' => 'You may not set a promotion or an installation fee.']);
        $this->post('/customers', $this->form(['installation_offer_uuid' => $this->offer()->uuid]))->assertSessionHasErrors('installation_offer_uuid');
    }

    public function test_a_manager_still_gives_free_months_up_to_the_cap_straight_away(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();

        $this->post('/customers', $this->form(['service_plans' => [$this->plan($this->tv, free: 3)]]))->assertSessionHasNoErrors();

        $grant = FreeMonthGrant::query()->where('customer_id', $this->created()->id)->sole();
        $this->assertSame([FreeMonthGrant::STATUS_APPROVED, 3], [$grant->status, $grant->months]);
    }

    public function test_an_agent_cannot_set_an_installation(): void
    {
        $this->actAs('kelvin@shalomtech.dev', 'agent');

        $this->post('/customers', $this->form(['installation_fee' => '10000']))->assertForbidden();
    }

    public function test_a_compensation_grant_with_an_arrears_write_off_needs_someone_elses_approval(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $customer = CustomerFactory::new()->create(['zone_id' => $this->zone->id, 'bill' => 2500, 'status' => 'active']);
        $customer->subscriptions()->create(['service_id' => $this->tv->id, 'price' => 2500]);

        $this->post("/customers/{$customer->uuid}/free-months", ['months' => 2, 'reason' => 'No signal for three weeks', 'write_off_amount' => '2500'])->assertSessionHasNoErrors();

        $grant = FreeMonthGrant::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame(FreeMonthGrant::REASON_COMPENSATION, $grant->reason);
        $this->assertSame($this->tv->id, $grant->service_id, 'one row per service, on its own timeline (D20)');
        $this->assertSame('pending', ArrearsAdjustment::query()->find($grant->arrears_adjustment_id)->status);

        $this->post("/free-months/{$grant->uuid}/approve")->assertForbidden();

        $this->admin();
        $this->post("/free-months/{$grant->uuid}/approve")->assertSessionHasNoErrors();
        $this->assertSame('2026-11', $grant->fresh()->start_period);
    }

    public function test_compensation_goes_after_the_services_free_and_paid_months(): void
    {
        // D20: TV free Oct–Nov, paid Dec–Feb → one compensation month is
        // March, so no paid month is lost.
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $offer = $this->offer();
        $this->post('/customers', $this->form([
            'installation_offer_uuid' => $offer->uuid,
            'installation_paid' => '10000',
            'service_plans' => [$this->plan($this->tv, free: 2, paid: 3)],
        ]))->assertSessionHasNoErrors();
        $customer = $this->created();

        $this->post("/customers/{$customer->uuid}/free-months", ['months' => 1, 'reason' => 'Outage'])->assertSessionHasNoErrors();
        $grant = FreeMonthGrant::query()->where('customer_id', $customer->id)->where('reason', FreeMonthGrant::REASON_COMPENSATION)->sole();

        $this->admin();
        $this->post("/free-months/{$grant->uuid}/approve")->assertSessionHasNoErrors();

        $this->assertSame('2027-03', $grant->fresh()->start_period);
    }

    public function test_compensation_for_one_service_waits_for_the_months_paid_ahead(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $customer = CustomerFactory::new()->create(['zone_id' => $this->zone->id, 'bill' => 5000, 'status' => 'active']);
        $customer->subscriptions()->create(['service_id' => $this->tv->id, 'price' => 2500]);
        $customer->subscriptions()->create(['service_id' => $this->internet->id, 'price' => 2500]);
        Manuscript::query()->create(['customer_id' => $customer->id, 'period' => '2026-10', 'bill' => 5000, 'total_arrears' => 0, 'credit' => 0, 'total_bill' => 0, 'prepaid_months_remaining' => 3, 'prepaid_rate' => 5000]);

        $this->post("/customers/{$customer->uuid}/free-months", ['months' => 1, 'reason' => 'Internet down', 'service_uuids' => [$this->internet->uuid]])->assertSessionHasNoErrors();
        $grant = FreeMonthGrant::query()->where('customer_id', $customer->id)->sole();

        $this->admin();
        $this->post("/free-months/{$grant->uuid}/approve")->assertSessionHasNoErrors();

        $this->assertSame('2027-02', $grant->fresh()->start_period, 'after Nov–Jan paid');
    }

    public function test_refund_installation_is_approved_by_someone_else_and_paid_out_through_a_bon(): void
    {
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $offer = $this->offer();
        $this->post('/customers', $this->form([
            'installation_offer_uuid' => $offer->uuid,
            'installation_paid' => '10000',
            'service_plans' => [$this->plan($this->tv, free: 2)],
        ]))->assertSessionHasNoErrors();
        $customer = $this->created();
        $charge = CustomerCharge::query()->where('customer_id', $customer->id)->sole();

        $this->post("/installation-charges/{$charge->uuid}/refund", ['amount' => 12000, 'reason' => 'Could not connect'])->assertSessionHasErrors('amount');
        $this->post("/installation-charges/{$charge->uuid}/refund", ['amount' => 10000, 'reason' => 'Could not connect'])->assertSessionHasNoErrors();
        $this->post("/installation-charges/{$charge->uuid}/refund/approve")->assertForbidden();

        $this->admin();
        $this->post("/installation-charges/{$charge->uuid}/refund/approve")->assertSessionHasNoErrors();

        $charge->refresh();
        $this->assertSame(CustomerCharge::STATUS_REFUNDED, $charge->status);
        $voucher = Voucher::query()->findOrFail($charge->refund_voucher_id);
        $this->assertSame('10000.00', (string) $voucher->amount);
        $this->assertSame('Customer refunds', $voucher->category->name);

        $grant = FreeMonthGrant::query()->where('customer_charge_id', $charge->id)->sole();
        $this->assertSame(1, $grant->months, 'October was given; November forfeited');
        $this->assertNotNull($grant->cancelled_at);
    }

    public function test_the_monthly_report_shows_installations_promo_cost_and_who_gave_what(): void
    {
        Cache::flush();
        $this->travelTo(Carbon::parse('2026-10-10 09:00', 'Africa/Lagos'));
        $this->manager();
        $offer = $this->offer();
        $this->post('/customers', $this->form([
            'installation_offer_uuid' => $offer->uuid,
            'installation_paid' => '10000',
            'service_plans' => [$this->plan($this->tv, free: 2)],
        ]))->assertSessionHasNoErrors();
        $customer = $this->created();
        $this->bill($customer, '2026-10');
        $this->bill($customer, '2026-11');

        $this->admin();

        $this->get('/reports?tier=monthly&date=2026-10')->assertOk()->assertInertia(fn ($page) => $page
            ->where('report.installations.by_offer.0.offer', $offer->name)
            ->where('report.installations.by_offer.0.count', 1)
            ->where('report.installations.installation_income', '10000.00'));

        $this->get('/reports?tier=monthly&date=2026-11')->assertOk()->assertInertia(fn ($page) => $page
            ->where('report.installations.promo_cost', '2500.00')
            ->where('report.installations.customers_on_promo', 1)
            ->where('report.installations.ending_soon.0.ends', '2026-11'));
    }

    public function test_the_preview_warns_about_a_possible_duplicate(): void
    {
        $this->manager();
        CustomerFactory::new()->create(['zone_id' => $this->zone->id, 'name' => 'Ebai Ndip', 'phone' => '+237 677 123 456']);

        $this->postJson('/customers/installation-preview', [...$this->form(name: 'Someone Else'), 'phone' => '677123456'])
            ->assertOk()
            ->assertJsonPath('duplicates.0.name', 'EBAI NDIP');
    }
}
