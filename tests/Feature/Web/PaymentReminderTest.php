<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\Customer;
use App\Models\Message;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\Zone;
use App\Services\PaymentReminderService;
use Database\Factories\CompanyFactory;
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
 * Payment reminders from "Not paid yet" (owner, 2026-12-07): a friendly
 * WhatsApp reminder with what is left to pay, the deadline, the MoMo number
 * and the office; each one sent is recorded.
 */
class PaymentReminderTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    private Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();
        $this->travelTo(Carbon::parse('2026-12-03 10:00', 'Africa/Lagos'));

        CompanyFactory::new()->current([
            'name' => 'SWECOM PLC',
            'momo_number' => '676876509',
            'momo_name' => 'SWECOM',
            'head_office' => 'Fiango',
            'location' => 'Kumba',
            'payment_deadline_day' => 5,
        ]);

        $this->zone = ZoneFactory::new()->create();
    }

    private function actingAsRole(string $role): User
    {
        $user = User::query()->where('email', 'kelvin@shalomtech.dev')->firstOrFail();
        TenantUser::query()->where('user_id', $user->id)->update(['role' => $role, 'branch_id' => null]);
        $this->actingAs($user);

        return $user;
    }

    private function billed(string $total, ?string $phone = '677123456'): Customer
    {
        $customer = CustomerFactory::new()->active()->create(['zone_id' => $this->zone->id, 'bill' => 2500, 'phone' => $phone, 'name' => 'Ayuk Mary']);
        ManuscriptFactory::new()->forPeriod('2026-12')->create([
            'customer_id' => $customer->id, 'bill' => 2500, 'total_arrears' => bcsub($total, '2500', 2), 'credit' => 0, 'total_bill' => $total, 'payment_expiration' => null,
        ]);

        return $customer;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(TestResponse $response, Customer $customer): ?array
    {
        return collect($response->viewData('page')['props']['customers']['data'])->firstWhere('uuid', $customer->uuid);
    }

    public function test_an_unpaid_customer_gets_a_friendly_whatsapp_reminder(): void
    {
        $this->actingAsRole('admin');
        $customer = $this->billed('2500');

        $response = $this->get('/payments/unpaid?zone_uuid='.$this->zone->uuid)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canRemind', true));

        $url = $this->row($response, $customer)['reminder_url'];
        $this->assertStringStartsWith('https://wa.me/237677123456?text=', $url);

        $message = rawurldecode(substr($url, strpos($url, 'text=') + 5));
        $this->assertStringContainsStringIgnoringCase('Hello Ayuk Mary, this is SWECOM PLC.', $message);
        $this->assertStringContainsString('December 2026 bill of 2,500 FCFA is due by 05 December 2026', $message);
        $this->assertStringContainsString('Pay by MoMo: 676876509 (SWECOM)', $message);
        $this->assertStringContainsString('Or pay in cash at our office (Fiango, Kumba)', $message);
        $this->assertStringContainsString('See your bill: ', $message);
        $this->assertStringContainsString('If you have already paid, thank you', $message);
    }

    public function test_after_the_deadline_the_reminder_says_it_was_due(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00', 'Africa/Lagos'));
        $customer = $this->billed('2500');

        $message = app(PaymentReminderService::class)->compose($customer, '2026-12', '2500.00');

        $this->assertStringContainsString('was due on 05 December 2026', $message);
        $this->assertStringContainsString('Please pay as soon as you can', $message);
    }

    public function test_sending_records_the_reminder_and_the_page_shows_it(): void
    {
        $user = $this->actingAsRole('admin');
        $customer = $this->billed('2500');
        $other = $this->billed('2500');

        $this->post("/payments/unpaid/{$customer->uuid}/remind")->assertSessionHasNoErrors()->assertSessionHas('success');

        $message = Message::query()->where('customer_id', $customer->id)->sole();
        $this->assertSame(PaymentReminderService::TYPE, $message->type);
        $this->assertSame('2026-12', $message->period);
        $this->assertSame($user->id, (int) $message->sent_by);
        $this->assertStringContainsString('2,500 FCFA', $message->content);

        $response = $this->get('/payments/unpaid?zone_uuid='.$this->zone->uuid)->assertOk();
        $this->assertSame($user->name, $this->row($response, $customer)['reminded']['by']);
        $this->assertNull($this->row($response, $other)['reminded']);

        $notReminded = $this->get('/payments/unpaid?not_reminded=1&zone_uuid='.$this->zone->uuid)->assertOk();
        $this->assertNull($this->row($notReminded, $customer));
        $this->assertNotNull($this->row($notReminded, $other));
    }

    public function test_a_customer_who_paid_part_is_still_owing_and_thanked_for_what_they_paid(): void
    {
        $this->actingAsRole('admin');
        $customer = $this->billed('5000');
        PaymentFactory::new()->create(['customer_id' => $customer->id, 'amount' => 2000, 'verification_status' => 'verified', 'processed_period' => null]);

        $unpaid = $this->get('/payments/unpaid?zone_uuid='.$this->zone->uuid)->assertOk();
        $this->assertNull($this->row($unpaid, $customer), 'Not on "Not paid" — they paid something.');

        $owing = $this->get('/payments/unpaid?tab=owing&zone_uuid='.$this->zone->uuid)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('summary.owing_count', 1)->where('summary.owing_total', '3000.00'));
        $row = $this->row($owing, $customer);
        $this->assertSame('3000.00', $row['owed']);
        $this->assertSame('2000.00', $row['paid_amount']);

        $message = rawurldecode(substr($row['reminder_url'], strpos($row['reminder_url'], 'text=') + 5));
        $this->assertStringContainsString('Thank you for the 2,000 FCFA you paid', $message);
        $this->assertStringContainsString('3,000 FCFA is still left to pay', $message);

        $this->post("/payments/unpaid/{$customer->uuid}/remind")->assertSessionHas('success');
        $this->assertSame(1, Message::query()->where('customer_id', $customer->id)->count());
    }

    public function test_a_customer_who_has_paid_is_not_reminded(): void
    {
        $this->actingAsRole('admin');
        $customer = $this->billed('2500');
        PaymentFactory::new()->create(['customer_id' => $customer->id, 'amount' => 2500, 'verification_status' => 'verified', 'processed_period' => null]);

        $this->post("/payments/unpaid/{$customer->uuid}/remind")->assertSessionHas('error');

        $this->assertSame(0, Message::query()->where('customer_id', $customer->id)->count());
    }

    public function test_no_whatsapp_number_means_no_reminder_link(): void
    {
        $this->actingAsRole('admin');
        $customer = $this->billed('2500', phone: null);

        $response = $this->get('/payments/unpaid?zone_uuid='.$this->zone->uuid)->assertOk();

        $this->assertNull($this->row($response, $customer)['reminder_url']);
    }

    public function test_a_past_month_cannot_be_reminded_about(): void
    {
        $this->actingAsRole('admin');
        $this->billed('2500');

        $this->get('/payments/unpaid?month=2026-11&zone_uuid='.$this->zone->uuid)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canRemind', false));
    }

    public function test_the_phone_gets_the_reminder_link_and_records_the_send(): void
    {
        $customer = $this->billed('2500');
        $token = $this->tokenForRole('admin');

        $response = $this->withToken($token)->getJson('/api/v1/payments/unpaid?zone_uuid='.$this->zone->uuid)
            ->assertOk()
            ->assertJsonPath('can_remind', true);
        $row = collect($response->json('unpaid'))->firstWhere('uuid', $customer->uuid);
        $this->assertStringStartsWith('https://wa.me/237677123456?text=', $row['reminder_url']);
        $this->assertNull($row['reminded']);
        $this->assertSame([], $response->json('owing'));

        $this->withToken($token)->postJson("/api/v1/payments/unpaid/{$customer->uuid}/remind")
            ->assertOk()
            ->assertJsonStructure(['message', 'reminded' => ['at', 'by']]);

        $this->assertSame('2026-12', Message::query()->where('customer_id', $customer->id)->sole()->period);

        $again = $this->withToken($token)->getJson('/api/v1/payments/unpaid?zone_uuid='.$this->zone->uuid)->assertOk();
        $this->assertNotNull(collect($again->json('unpaid'))->firstWhere('uuid', $customer->uuid)['reminded']);
    }

    public function test_the_phone_cannot_remind_a_customer_who_owes_nothing_or_without_the_permission(): void
    {
        $paid = $this->billed('2500');
        PaymentFactory::new()->create(['customer_id' => $paid->id, 'amount' => 2500, 'verification_status' => 'verified', 'processed_period' => null]);

        $this->withToken($this->tokenForRole('admin'))->postJson("/api/v1/payments/unpaid/{$paid->uuid}/remind")->assertStatus(422);
        $this->withToken($this->tokenForRole('worker'))->postJson("/api/v1/payments/unpaid/{$this->billed('2500')->uuid}/remind")->assertForbidden();

        $this->assertSame(0, Message::query()->where('type', PaymentReminderService::TYPE)->count());
    }

    public function test_only_roles_allowed_to_send_reminders_can(): void
    {
        $this->actingAsRole('worker');
        $customer = $this->billed('2500');

        $this->post("/payments/unpaid/{$customer->uuid}/remind")->assertForbidden();

        $this->assertSame(0, Message::query()->where('customer_id', $customer->id)->count());
    }
}
