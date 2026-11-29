<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\BillBatch;
use App\Models\Customer;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\Zone;
use App\Services\ManuscriptService;
use App\Services\SendQueueService;
use Database\Factories\CompanyFactory;
use Database\Factories\CustomerFactory;
use Database\Factories\ManuscriptFactory;
use Database\Factories\ZoneFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * Which bills to print (owner, 2026-11-28): send on WhatsApp first, then
 * print only what's left ("Not sent yet"), or only customers with no
 * WhatsApp number. A customer who asked for paper is always printed, and a
 * "Skip" on the To-send list counts as not sent. The phone's WhatsApp send
 * now records itself too (POST /api/v1/bills/{customer}/sent).
 */
class BillDeliveryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    private Zone $zone;

    private string $period;

    /** @var array<string, Customer> */
    private array $customers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();

        CompanyFactory::new()->create();
        $this->period = Carbon::now()->format('Y-m');
        $this->zone = ZoneFactory::new()->create(['name' => 'ZZ '.Str::random(6)]);

        $skipped = ['channel' => SendQueueService::CHANNEL_SKIPPED, 'at' => now()->toIso8601String(), 'by' => null, 'to' => null];
        $sent = ['channel' => 'whatsapp_manual', 'at' => now()->toIso8601String(), 'by' => null, 'to' => '237677000001'];

        $this->bill('sent', '677000001', [$sent]);
        $this->bill('unsent', '677000002', []);
        $this->bill('skipped', '677000003', [$skipped]);
        $this->bill('no_phone', null, []);
        $this->bill('bad_phone', '6770', []);
        $this->bill('paper', '677000004', [$sent], 'print');
    }

    /**
     * @param  list<array<string, mixed>>  $sentLog
     */
    private function bill(string $key, ?string $phone, array $sentLog, string $channel = 'whatsapp'): void
    {
        $customer = CustomerFactory::new()->active()->create([
            'zone_id' => $this->zone->id, 'name' => 'Cust '.$key, 'phone' => $phone, 'bill' => 2500, 'preferred_channel' => $channel,
        ]);
        ManuscriptFactory::new()->forPeriod($this->period)->create([
            'customer_id' => $customer->id, 'bill' => 2500, 'total_bill' => 2500, 'sent_log' => $sentLog,
        ]);

        $this->customers[$key] = $customer;
    }

    /**
     * @return list<string>
     */
    private function recipients(string $delivery): array
    {
        $result = app(ManuscriptService::class)->billRecipients([
            'period' => $this->period, 'zone_uuid' => $this->zone->uuid, 'delivery' => $delivery,
        ]);

        $keys = array_flip(array_map(fn (Customer $c): int => $c->id, $this->customers));

        return $result['customers']->map(fn (Customer $c): string => $keys[$c->id])->sort()->values()->all();
    }

    private function actingAsRole(string $role): void
    {
        $user = User::query()->where('email', 'kelvin@shalomtech.dev')->firstOrFail();
        TenantUser::query()->where('user_id', $user->id)->update(['role' => $role, 'branch_id' => null]);

        $this->actingAs($user);
    }

    public function test_not_sent_prints_unsent_skipped_and_paper_customers_only(): void
    {
        $this->assertSame(['bad_phone', 'no_phone', 'paper', 'skipped', 'unsent'], $this->recipients(ManuscriptService::DELIVERY_NOT_SENT));
    }

    public function test_no_whatsapp_prints_missing_and_unusable_numbers_and_paper_customers(): void
    {
        $this->assertSame(['bad_phone', 'no_phone', 'paper'], $this->recipients(ManuscriptService::DELIVERY_NO_WHATSAPP));
    }

    public function test_all_prints_everyone_and_an_unknown_choice_means_all(): void
    {
        $everyone = ['bad_phone', 'no_phone', 'paper', 'sent', 'skipped', 'unsent'];

        $this->assertSame($everyone, $this->recipients(ManuscriptService::DELIVERY_ALL));
        $this->assertSame($everyone, $this->recipients('nonsense'));
    }

    public function test_the_split_counts_each_choice(): void
    {
        $split = app(ManuscriptService::class)->billDeliverySplit(['period' => $this->period, 'zone_uuid' => $this->zone->uuid]);

        $this->assertSame(['all' => 6, 'not_sent' => 5, 'no_whatsapp' => 3, 'sent' => 1], $split);
    }

    public function test_bills_to_pay_counts_exactly_who_gets_a_bill(): void
    {
        $nothingDue = CustomerFactory::new()->active()->create(['zone_id' => $this->zone->id]);
        ManuscriptFactory::new()->forPeriod($this->period)->create(['customer_id' => $nothingDue->id, 'total_bill' => 0]);
        $disconnected = CustomerFactory::new()->create(['zone_id' => $this->zone->id, 'status' => 'disconnected']);
        ManuscriptFactory::new()->forPeriod($this->period)->create(['customer_id' => $disconnected->id, 'total_bill' => 2500]);

        $filters = ['period' => $this->period, 'zone_uuid' => $this->zone->uuid];
        $summary = app(ManuscriptService::class)->summary($filters);

        $this->assertSame(8, $summary['total_customers']);
        $this->assertSame(6, $summary['bills_to_pay']);
        $this->assertSame(0, $summary['vip_not_billed']);
        $this->assertCount(6, app(ManuscriptService::class)->billRecipients($filters)['customers']);
    }

    public function test_vips_not_billed_are_never_counted_as_customers_or_bills(): void
    {
        $vip = CustomerFactory::new()->active()->create(['zone_id' => $this->zone->id, 'level' => Customer::LEVEL_VIP, 'vip_billed' => false]);
        ManuscriptFactory::new()->forPeriod($this->period)->create(['customer_id' => $vip->id, 'total_bill' => 0]);
        $billedVip = CustomerFactory::new()->active()->create(['zone_id' => $this->zone->id, 'level' => Customer::LEVEL_VIP, 'vip_billed' => true]);
        ManuscriptFactory::new()->forPeriod($this->period)->create(['customer_id' => $billedVip->id, 'total_bill' => 2500]);

        $filters = ['period' => $this->period, 'zone_uuid' => $this->zone->uuid];
        $summary = app(ManuscriptService::class)->summary($filters);

        // The six fixtures plus the VIP who is billed; the reserved VIP stands apart.
        $this->assertSame(7, $summary['total_customers']);
        $this->assertSame(7, $summary['bills_to_pay']);
        $this->assertSame(1, $summary['vip_not_billed']);
        $this->assertCount(7, app(ManuscriptService::class)->billRecipients($filters)['customers']);
    }

    public function test_generating_not_sent_bills_queues_only_those_and_remembers_the_choice(): void
    {
        Bus::fake();
        $this->actingAsRole('manager');

        $this->post('/manuscripts/bills/generate', ['period' => $this->period, 'zone_uuid' => $this->zone->uuid, 'delivery' => 'not_sent'])
            ->assertSessionHas('success');

        $batch = BillBatch::query()->where('period', $this->period)->latest('id')->firstOrFail();
        $this->assertSame(5, $batch->total_bills);
        $this->assertSame('not_sent', $batch->filters['delivery']);
    }

    public function test_an_invalid_choice_is_refused(): void
    {
        Bus::fake();
        $this->actingAsRole('manager');

        $this->post('/manuscripts/bills/generate', ['period' => $this->period, 'zone_uuid' => $this->zone->uuid, 'delivery' => 'everyone'])
            ->assertSessionHas('error');

        Bus::assertNothingBatched();
    }

    public function test_nothing_left_to_print_says_so(): void
    {
        Bus::fake();
        $this->actingAsRole('manager');
        $zone = ZoneFactory::new()->create(['name' => 'ZZ '.Str::random(6)]);
        $customer = CustomerFactory::new()->active()->create(['zone_id' => $zone->id, 'phone' => '677000009', 'bill' => 2500]);
        ManuscriptFactory::new()->forPeriod($this->period)->create(['customer_id' => $customer->id, 'bill' => 2500, 'total_bill' => 2500]);

        $this->post('/manuscripts/bills/generate', ['period' => $this->period, 'zone_uuid' => $zone->uuid, 'delivery' => 'no_whatsapp'])
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'has a WhatsApp number'));
    }

    public function test_the_phone_records_a_whatsapp_send_so_the_bill_is_not_printed(): void
    {
        $unsent = $this->customers['unsent'];

        $this->withToken($this->tokenForRole('manager'))
            ->postJson("/api/v1/bills/{$unsent->uuid}/sent")
            ->assertOk()
            ->assertJsonPath('period', $this->period);

        $this->assertSame('whatsapp_manual', $unsent->latestManuscript()->first()->sent_log[0]['channel']);
        $this->assertNotContains('unsent', $this->recipients(ManuscriptService::DELIVERY_NOT_SENT));
    }

    public function test_the_phone_cannot_mark_a_bill_sent_when_there_is_nothing_to_pay(): void
    {
        $customer = CustomerFactory::new()->active()->create(['zone_id' => $this->zone->id, 'phone' => '677000010']);
        ManuscriptFactory::new()->forPeriod($this->period)->create(['customer_id' => $customer->id, 'total_bill' => 0]);

        $this->withToken($this->tokenForRole('manager'))
            ->postJson("/api/v1/bills/{$customer->uuid}/sent")
            ->assertUnprocessable();
    }
}
