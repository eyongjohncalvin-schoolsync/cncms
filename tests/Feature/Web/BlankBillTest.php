<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\BlankBillPrint;
use App\Models\Branch;
use App\Models\Service;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\BlankBillService;
use Database\Factories\BranchFactory;
use Database\Factories\CompanyFactory;
use Database\Factories\ZoneFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * Blank bills (owner, 2026-11-30) — POST /manuscripts/bills/blank: bills
 * with no customer on them for agents who meet a customer not yet in the
 * system. Each bill gets its own BL serial, each run is logged, and the
 * standard monthly price is printed.
 */
class BlankBillTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    private User $user;

    private string $period;

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();

        CompanyFactory::new()->create();
        $this->period = Carbon::now()->format('Y-m');
        $this->user = User::query()->where('email', 'kelvin@shalomtech.dev')->firstOrFail();
    }

    private function actingAsRole(string $role): void
    {
        TenantUser::query()->where('user_id', $this->user->id)->update(['role' => $role, 'branch_id' => null]);

        $this->actingAs($this->user);
    }

    public function test_printing_blank_bills_returns_a_pdf_and_logs_the_serial_range(): void
    {
        $this->actingAsRole('manager');
        $zone = ZoneFactory::new()->create();

        $response = $this->post('/manuscripts/bills/blank', [
            'period' => $this->period, 'zone_uuid' => $zone->uuid, 'quantity' => 6, 'density' => 3,
        ]);

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());

        $print = BlankBillPrint::query()->latest('id')->firstOrFail();
        $this->assertSame(6, $print->quantity);
        $this->assertSame($zone->id, $print->zone_id);
        $this->assertSame($this->user->id, $print->printed_by);
        $this->assertSame(5, $print->last_number - $print->first_number);
        $this->assertStringContainsString($print->firstSerial(), (string) $response->headers->get('Content-Disposition'));
    }

    public function test_each_run_continues_the_serials_without_overlap(): void
    {
        $service = app(BlankBillService::class);

        $first = $service->record($this->period, null, 4, 2, null);
        $second = $service->record($this->period, null, 3, 2, null);

        $this->assertSame($first->last_number + 1, $second->first_number);
        $this->assertMatchesRegularExpression('/^BL-\d{4}-\d{6}$/', $second->firstSerial());
    }

    public function test_every_bill_carries_its_own_serial_the_standard_price_and_no_customer(): void
    {
        $default = Service::default();
        $this->assertNotNull($default, 'The tenant seeds a default service.');

        $print = app(BlankBillService::class)->record($this->period, null, 3, 3, null);
        $bills = app(BlankBillService::class)->billData($print);

        $this->assertCount(3, $bills);
        $this->assertSame(
            [$print->firstSerial(), BlankBillPrint::serial($print->serial_year, $print->first_number + 1), $print->lastSerial()],
            array_column($bills, 'bill_number'),
        );
        $this->assertTrue($bills[0]['is_blank']);
        $this->assertEmpty($bills[0]['customer']->name);
        $this->assertSame(number_format((float) $default->price, 2, '.', ''), $print->price);
        $this->assertSame($print->price, $bills[0]['blank_price']);
    }

    public function test_every_layout_renders(): void
    {
        $service = app(BlankBillService::class);

        foreach (BlankBillService::DENSITIES as $density) {
            $pdf = $service->pdf($service->record($this->period, null, 2, $density, null));

            $this->assertStringStartsWith('%PDF', $pdf, "density {$density}");
        }
    }

    public function test_an_earlier_run_downloads_again_with_the_same_serials(): void
    {
        $this->actingAsRole('manager');
        $print = app(BlankBillService::class)->record($this->period, null, 2, 2, null);
        $before = BlankBillPrint::query()->count();

        $this->get("/manuscripts/bills/blank/{$print->uuid}")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame($before, BlankBillPrint::query()->count());
    }

    public function test_the_latest_runs_are_listed(): void
    {
        $this->actingAsRole('manager');
        $print = app(BlankBillService::class)->record($this->period, null, 5, 3, $this->user->id);

        $this->getJson('/manuscripts/bills/blank')
            ->assertOk()
            ->assertJsonPath('prints.0.uuid', $print->uuid)
            ->assertJsonPath('prints.0.quantity', 5)
            ->assertJsonPath('prints.0.first_serial', $print->firstSerial())
            ->assertJsonPath('prints.0.printed_by', $this->user->name);
    }

    public function test_too_many_or_a_bad_layout_is_refused(): void
    {
        $this->actingAsRole('manager');

        $this->postJson('/manuscripts/bills/blank', ['period' => $this->period, 'quantity' => BlankBillService::MAX_QUANTITY + 1, 'density' => 3])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->postJson('/manuscripts/bills/blank', ['period' => $this->period, 'quantity' => 5, 'density' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('density');

        $this->postJson('/manuscripts/bills/blank', ['period' => '2026-13', 'quantity' => 5, 'density' => 3])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period');
    }

    public function test_a_branch_user_never_sees_another_branchs_blank_bills(): void
    {
        $buea = BranchFactory::new()->create(['name' => 'Buea']);
        $bueaZone = ZoneFactory::new()->create(['branch_id' => $buea->id]);
        $bueaPrint = app(BlankBillService::class)->record($this->period, $bueaZone, 3, 3, null);
        $headquartersPrint = app(BlankBillService::class)->record($this->period, null, 3, 3, null);

        $this->assertSame($buea->id, $bueaPrint->branch_id);
        $this->assertSame(Branch::headquartersId(), $headquartersPrint->branch_id);

        TenantUser::query()->where('user_id', $this->user->id)->update(['role' => 'manager', 'branch_id' => $buea->id]);
        $this->actingAs($this->user);

        $this->get("/manuscripts/bills/blank/{$headquartersPrint->uuid}")->assertNotFound();
        $this->get("/manuscripts/bills/blank/{$bueaPrint->uuid}")->assertOk();

        $uuids = array_column($this->getJson('/manuscripts/bills/blank')->assertOk()->json('prints'), 'uuid');
        $this->assertContains($bueaPrint->uuid, $uuids);
        $this->assertNotContains($headquartersPrint->uuid, $uuids);
    }

    public function test_someone_who_cannot_print_bills_is_refused(): void
    {
        $this->actingAsRole('agent');

        $this->post('/manuscripts/bills/blank', ['period' => $this->period, 'quantity' => 5, 'density' => 3])->assertForbidden();
        $this->getJson('/manuscripts/bills/blank')->assertForbidden();
        $this->assertSame(0, BlankBillPrint::query()->count());
    }
}
