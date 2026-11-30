<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use App\DataTransferObjects\ResolveComplaintData;
use App\Models\Notification;
use App\Models\TenantUser;
use App\Models\User;
use App\Repositories\Eloquent\NotificationRepository;
use App\Services\ComplaintService;
use App\Services\NotificationService;
use Database\Factories\ComplaintFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Api\Concerns\InteractsWithTenantRoles;
use Tests\TestCase;

/**
 * Notification noise (owner, 2026-11-30: "very noisy … even when you mark
 * all read, it still appears when you log in"): a notification whose cause
 * was dealt with stops asking everyone (resolved_at), an old emergency
 * stops re-opening the banner, the banner has "Acknowledge all", and the
 * phone can mark everything read on the server.
 */
class NotificationNoiseTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithTenantRoles;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->initializeTenant();
        $this->user = User::query()->where('email', 'kelvin@shalomtech.dev')->firstOrFail();
        TenantUser::query()->where('user_id', $this->user->id)->update(['role' => 'manager', 'is_investor' => false, 'branch_id' => null]);
        $this->actingAs($this->user);
    }

    /**
     * @return array{unread_count: int, items: list<array<string, mixed>>, emergency: list<array<string, mixed>>}
     */
    private function feed(): array
    {
        $feed = null;

        $this->get('/dashboard')->assertOk()->assertInertia(function (Assert $page) use (&$feed) {
            $feed = $page->toArray()['props']['notifications'];
        });

        return $feed;
    }

    private function send(string $severity, string $sourceType, string $sourceUuid): Notification
    {
        return app(NotificationService::class)->broadcastToUser($this->user, 'test.noise', $severity, 'Act on this', 'Body', null, $sourceType, $sourceUuid);
    }

    public function test_a_dealt_with_item_stops_counting_as_unread_and_reads_as_read(): void
    {
        $before = $this->feed()['unread_count'];
        $source = (string) Str::uuid();
        $notification = $this->send('warning', 'voucher', $source);

        $this->assertSame($before + 1, $this->feed()['unread_count']);

        $this->assertSame(1, app(NotificationService::class)->resolveSource('voucher', $source));

        $feed = $this->feed();
        $this->assertSame($before, $feed['unread_count']);
        $item = collect($feed['items'])->firstWhere('uuid', $notification->uuid);
        $this->assertNotNull($item['read_at'], 'The phone sees it as read too.');
        $this->assertNotNull($item['acknowledged_at']);
    }

    public function test_a_notice_sent_after_the_decision_stays_unread(): void
    {
        $source = (string) Str::uuid();
        $this->send('warning', 'voucher', $source);
        app(NotificationService::class)->resolveSource('voucher', $source);

        $outcome = $this->send('info', 'voucher', $source);

        $item = collect($this->feed()['items'])->firstWhere('uuid', $outcome->uuid);
        $this->assertNull($item['read_at']);
    }

    public function test_resolving_a_complaint_clears_its_emergencies_for_everyone(): void
    {
        $complaint = ComplaintFactory::new()->submittedBy($this->user->id)->create();
        $emergency = $this->send('emergency', 'complaint', $complaint->uuid);

        $this->assertContains($emergency->uuid, array_column($this->feed()['emergency'], 'uuid'));

        app(ComplaintService::class)->resolve($complaint, new ResolveComplaintData('Fixed the cable'), $this->user->id);

        $this->assertNotContains($emergency->uuid, array_column($this->feed()['emergency'], 'uuid'));
        $this->assertNotNull($emergency->fresh()->resolved_at);
    }

    public function test_an_emergency_older_than_a_week_no_longer_holds_the_banner(): void
    {
        $old = $this->send('emergency', 'complaint', (string) Str::uuid());
        $old->forceFill(['created_at' => now()->subDays(NotificationRepository::EMERGENCY_DAYS + 1)])->save();
        $fresh = $this->send('emergency', 'complaint', (string) Str::uuid());

        $banner = array_column($this->feed()['emergency'], 'uuid');

        $this->assertNotContains($old->uuid, $banner);
        $this->assertContains($fresh->uuid, $banner);
    }

    public function test_acknowledge_all_clears_the_banner_and_the_badge(): void
    {
        $this->send('emergency', 'complaint', (string) Str::uuid());
        $this->send('emergency', 'complaint', (string) Str::uuid());
        $unreadBefore = $this->feed()['unread_count'];

        $this->post('/notifications/acknowledge-all')->assertRedirect();

        $feed = $this->feed();
        $this->assertSame([], $feed['emergency']);
        $this->assertLessThanOrEqual($unreadBefore - 2, $feed['unread_count']);
    }

    public function test_the_phone_marks_everything_read_on_the_server(): void
    {
        $this->send('info', 'voucher', (string) Str::uuid());
        $this->send('warning', 'voucher', (string) Str::uuid());

        $this->withToken($this->tokenForRole('manager'))
            ->postJson('/api/v1/notifications/read-all')
            ->assertOk();

        $this->assertSame(0, $this->feed()['unread_count']);
    }

    public function test_resolving_nothing_is_harmless(): void
    {
        $this->assertSame(0, app(NotificationService::class)->resolveSource('voucher', null));
        $this->assertSame(0, app(NotificationService::class)->resolveSource('voucher', (string) Str::uuid()));
    }
}
