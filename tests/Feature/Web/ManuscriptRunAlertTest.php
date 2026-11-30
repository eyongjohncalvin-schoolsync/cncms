<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\Models\CommandRun;
use App\Models\Customer;
use App\Models\Notification;
use App\Models\ScheduledTask;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\ManuscriptGenerationBatchService;
use App\Services\ManuscriptRunAlertService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * Runs nobody finished (owner, 2026-11-30): a scheduled December run sat in
 * review for five days, unseen, and blocked every manual run. A scheduled
 * run that is ready (or failed) now alerts whoever can publish runs, shows
 * as a banner on Manuscripts and the Dashboard, escalates to the owner after
 * 24 hours, and the Run dialog says how many customers will be billed.
 */
class ManuscriptRunAlertTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    private const string PERIOD = '2031-03';

    private User $kelvin;

    private User $patience;

    private User $divine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();
        TenantUser::query()->where('tenant_id', 'swecom')->update(['branch_id' => null]);

        $this->kelvin = $this->withRole('kelvin@shalomtech.dev', 'super');
        $this->patience = $this->withRole('patience@shalomtech.dev', 'admin');
        $this->divine = $this->withRole('divine@shalomtech.dev', 'agent');
    }

    private function withRole(string $email, string $role): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        TenantUser::query()->where('user_id', $user->id)->update(['role' => $role]);

        return $user;
    }

    private function makeRun(string $status, bool $scheduled = true): CommandRun
    {
        return CommandRun::query()->create([
            'command' => ManuscriptRunAlertService::COMMAND,
            'period' => self::PERIOD,
            'ran_at' => now(),
            'metadata' => ['tenant' => 'swecom', 'trigger' => $scheduled ? 'scheduled' : 'manual'],
            'status' => $status,
            'scheduled_task_id' => $scheduled ? ScheduledTask::query()->firstOrCreate(['task_type' => 'manuscript_generation'])->id : null,
        ]);
    }

    /**
     * @return list<int>
     */
    private function alerted(string $type, string $uuid): array
    {
        return Notification::query()->where('type', $type)->where('source_uuid', $uuid)
            ->pluck('recipient_user_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
    }

    public function test_a_scheduled_run_ready_for_review_alerts_the_people_who_can_publish(): void
    {
        $run = $this->makeRun('queued');

        app(ManuscriptGenerationBatchService::class)->handleBatchSucceeded($run->id, false, null);

        $this->assertSame('pending_review', $run->fresh()->status);
        $alerted = $this->alerted('manuscript.review_ready', $run->uuid);
        $this->assertContains($this->kelvin->id, $alerted);
        $this->assertContains($this->patience->id, $alerted);
        $this->assertNotContains($this->divine->id, $alerted);
        $this->assertSame('urgent', Notification::query()->where('type', 'manuscript.review_ready')->where('source_uuid', $run->uuid)->value('severity'));
    }

    public function test_a_failed_scheduled_run_alerts_but_a_failed_manual_one_does_not(): void
    {
        $scheduled = $this->makeRun('queued');
        app(ManuscriptGenerationBatchService::class)->handleBatchFailed($scheduled->id, new RuntimeException('chunk crashed'));

        $this->assertSame('failed', $scheduled->fresh()->status);
        $this->assertContains($this->kelvin->id, $this->alerted('manuscript.run_failed', $scheduled->uuid));

        $scheduled->delete();
        $manual = $this->makeRun('queued', scheduled: false);
        app(ManuscriptGenerationBatchService::class)->handleBatchFailed($manual->id, new RuntimeException('chunk crashed'));

        $this->assertSame([], $this->alerted('manuscript.run_failed', $manual->uuid));
    }

    public function test_a_run_left_in_review_for_a_day_escalates_to_the_owner_once(): void
    {
        $run = $this->makeRun('pending_review');
        $run->forceFill(['created_at' => now()->subHours(25)])->save();

        $this->artisan('alerts:escalate', ['tenant' => 'swecom'])->assertSuccessful();
        $this->artisan('alerts:escalate', ['tenant' => 'swecom'])->assertSuccessful();

        $this->assertSame([$this->kelvin->id], $this->alerted('inbox.escalated', $run->uuid));
    }

    public function test_a_fresh_run_in_review_is_not_escalated_yet(): void
    {
        $run = $this->makeRun('pending_review');

        $this->artisan('alerts:escalate', ['tenant' => 'swecom'])->assertSuccessful();

        $this->assertSame([], $this->alerted('inbox.escalated', $run->uuid));
    }

    public function test_the_banner_lists_unfinished_runs_for_those_who_can_act_only(): void
    {
        $run = $this->makeRun('pending_review');

        $this->actingAs($this->patience);
        $this->get('/manuscripts')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('waitingRuns', fn ($runs): bool => collect($runs)->contains(
                fn (array $item): bool => $item['uuid'] === $run->uuid && $item['status'] === 'pending_review' && $item['period_label'] === 'March 2031' && $item['trigger'] === 'scheduled',
            )));

        $this->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('waitingRuns', fn ($runs): bool => collect($runs)->pluck('uuid')->contains($run->uuid)));

        $run->update(['status' => 'published']);
        $this->assertNotContains($run->uuid, array_column(app(ManuscriptRunAlertService::class)->waiting(app(TenantContext::class)), 'uuid'));
    }

    public function test_an_agent_sees_no_banner(): void
    {
        $this->makeRun('pending_review');

        $this->actingAs($this->divine);
        $this->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('waitingRuns', []));
    }

    public function test_the_run_dialog_says_how_many_will_be_billed_and_flags_a_waiting_run(): void
    {
        $period = now()->addMonthNoOverflow()->format('Y-m');
        $run = CommandRun::query()->create([
            'command' => ManuscriptRunAlertService::COMMAND, 'period' => $period, 'ran_at' => now(),
            'metadata' => ['trigger' => 'scheduled'], 'status' => 'pending_review',
        ]);

        $this->actingAs($this->patience);
        $response = $this->getJson('/manuscripts/pre-run-review?period='.$period)->assertOk();

        $expected = Customer::query()->where('status', 'active')->billed()->count();
        $this->assertSame($expected, $response->json('will_bill'));
        $this->assertSame($run->uuid, $response->json('waiting_run.uuid'));
    }
}
