<?php

declare(strict_types=1);

namespace App\Services;

use App\DataTransferObjects\NotificationData;
use App\Http\Resources\NotificationResource;
use App\Jobs\SendPushNotificationJob;
use App\Models\ArrearsAdjustment;
use App\Models\Complaint;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Remittance;
use App\Models\User;
use App\Models\Voucher;
use App\Repositories\Contracts\NotificationRepositoryInterface;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/**
 * Public API for the in-app notification system (in-app-notifications.md).
 * This is the client surface other backend features — most notably the
 * Complaint Desk (references/complaint-desk.md) — call directly as plain
 * PHP, e.g.:
 *
 *   $notifications->broadcastToUser($assignee, 'complaint.assigned', 'info', ...);
 *   $notifications->broadcastToRole('investor', 'complaint.investor_notice', 'emergency', ...);
 *   $notifications->broadcastToAll(...); // nothing uses it since 2026-11-01 — complaints go to the team and the branch
 *
 * None of those calls require the caller to know anything about the
 * notifications/notification_recipients schema, the lazy fan-out
 * mechanism, or the investor special case — that's all encapsulated
 * below and in App\Repositories\Eloquent\NotificationRepository.
 *
 * The remaining methods (feedForUser/markRead/markAllRead/acknowledge)
 * are the read/write side used by App\Http\Controllers\
 * NotificationController and App\Http\Middleware\HandleInertiaRequests —
 * not expected to be called by other features.
 */
class NotificationService
{
    /**
     * Win 3 (perf): per-tenant cache version fronting feedForUser(). It's
     * appended to that method's cache key and bumped by every write path in
     * this class (create / markRead / markAllRead / acknowledge). Bumping a
     * single counter rather than enumerating recipients keeps invalidation
     * O(1): fan-out is lazy and role-based (in-app-notifications.md §3), so
     * one broadcast can change every user's feed, and "the whole tenant's
     * feeds may have moved" is both true and cheap to say this way. Plain
     * string key — App\Tenancy\CacheTenancyBootstrapper already scopes it
     * per tenant.
     */
    private const string FEED_VERSION_KEY = 'notifications:feed_version';

    public function __construct(
        private readonly NotificationRepositoryInterface $notifications,
    ) {}

    /**
     * The one choke point every broadcastTo*() helper below funnels
     * through — so it's also the one place the mobile push "fast channel"
     * (mobile-push-notifications build notes) is wired in, as a direct call
     * rather than a model observer (this codebase's established preference
     * for explicit call-site wiring over implicit event listeners).
     * Unconditional dispatch: SendPushNotificationJob itself is the single
     * place that decides whether this particular notification is actually
     * push-eligible (severity, audience) — see its class doc — so this
     * stays a plain one-line hook regardless of what kind of notification
     * was just created.
     */
    public function create(NotificationData $data): Notification
    {
        $attributes = $data->toAttributes();
        // Branches v2 D12: a notification about one branch's bon, handover,
        // adjustment or complaint is that branch's (null = company-wide).
        $attributes['branch_id'] ??= $this->branchOfSource($data->sourceType, $data->sourceUuid);

        $notification = $this->notifications->create($attributes);

        SendPushNotificationJob::dispatch($notification->uuid);

        // A new notification can land in any matching user's lazily-computed
        // feed — invalidate every cached feedForUser() result for the tenant.
        $this->bumpFeedVersion();

        return $notification;
    }

    /**
     * Targets exactly one user, regardless of their role.
     */
    public function broadcastToUser(
        User $user,
        string $type,
        string $severity,
        string $title,
        string $body,
        ?string $link = null,
        ?string $sourceType = null,
        ?string $sourceUuid = null,
        ?int $branchId = null,
    ): Notification {
        return $this->create(new NotificationData(
            type: $type,
            severity: $severity,
            title: $title,
            body: $body,
            link: $link,
            sourceType: $sourceType,
            sourceUuid: $sourceUuid,
            broadcastScope: 'user',
            recipientUserId: $user->id,
            branchId: $branchId,
        ));
    }

    /**
     * Targets every tenant user currently holding $role — including a
     * user who is only promoted into (or hired/added into) that role
     * AFTER this call, since fan-out is computed lazily at read time, not
     * written eagerly here (in-app-notifications.md section 3). Pass
     * 'investor' to target the investor tier (tenant_users.is_investor —
     * see rbac-permissions.md section 7), not a `role` column value.
     *
     * $role = 'all' is accepted as a convenience alias for
     * broadcastToAll(), since callers occasionally reach for
     * broadcastToRole('all', ...) — it's handled identically either way.
     */
    public function broadcastToRole(
        string $role,
        string $type,
        string $severity,
        string $title,
        string $body,
        ?string $link = null,
        ?string $sourceType = null,
        ?string $sourceUuid = null,
        ?int $branchId = null,
    ): Notification {
        if ($role === 'all') {
            return $this->broadcastToAll($type, $severity, $title, $body, $link, $sourceType, $sourceUuid, $branchId);
        }

        return $this->create(new NotificationData(
            type: $type,
            severity: $severity,
            title: $title,
            body: $body,
            link: $link,
            sourceType: $sourceType,
            sourceUuid: $sourceUuid,
            broadcastScope: 'role',
            recipientRole: $role,
            branchId: $branchId,
        ));
    }

    /**
     * Targets every tenant user, regardless of role.
     */
    public function broadcastToAll(
        string $type,
        string $severity,
        string $title,
        string $body,
        ?string $link = null,
        ?string $sourceType = null,
        ?string $sourceUuid = null,
        ?int $branchId = null,
    ): Notification {
        return $this->create(new NotificationData(
            type: $type,
            severity: $severity,
            title: $title,
            body: $body,
            link: $link,
            sourceType: $sourceType,
            sourceUuid: $sourceUuid,
            broadcastScope: 'all',
            branchId: $branchId,
        ));
    }

    /**
     * Everything App\Http\Middleware\HandleInertiaRequests' shared
     * `notifications` prop and the bell dropdown need in one call: the
     * recent list (with this user's own read/acknowledge state attached),
     * the unread badge count, and any unacknowledged emergency
     * notifications for the persistent banner.
     *
     * @return array{items: array<int, array<string, mixed>>, unread_count: int, emergency: array<int, array<string, mixed>>}
     */
    public function feedForUser(User $user, TenantContext $context, int $limit = 20): array
    {
        $isInvestor = (bool) $context->tenantUser->is_investor;

        // Win 3 (perf): these 3 uncached repo queries otherwise run on EVERY
        // Inertia response, EVERY 60s poll tick from EVERY open tab, and
        // every mobile GET /sync/pull. Cache the assembled feed per
        // (version, user, role, investor, limit). The version key — bumped
        // by every write path in this class — is the real invalidation; the
        // 30s TTL is only a backstop so a missed bump can't stick long,
        // keeping the bell near-real-time.
        $key = sprintf(
            'notifications:feed:v%d:u%d:%s:%d:%d:b%s',
            $this->feedVersion(),
            $user->id,
            $context->role,
            (int) $isInvestor,
            $limit,
            // Branches v2 D12: the fence changes what the feed holds.
            $context->isFenced() ? (string) $context->branchId : 'all',
        );

        return Cache::remember($key, now()->addSeconds(30), function () use ($user, $context, $isInvestor, $limit): array {
            $recent = $this->notifications->recentForUser($user->id, $context->role, $isInvestor, $limit);
            $emergencies = $this->notifications->unacknowledgedEmergenciesForUser($user->id, $context->role, $isInvestor);

            return [
                'items' => NotificationResource::collection($recent)->resolve(),
                'unread_count' => $this->notifications->unreadCountForUser($user->id, $context->role, $isInvestor),
                'emergency' => NotificationResource::collection($emergencies)->resolve(),
            ];
        });
    }

    public function markRead(Notification $notification, User $user): void
    {
        $this->notifications->markRead($notification, $user->id);
        $this->bumpFeedVersion();
    }

    /**
     * The phone's "these were on screen" — marks each of $uuids read for
     * $user, skipping any not addressed to them. Returns how many were.
     *
     * @param  list<string>  $uuids
     */
    public function markManyRead(array $uuids, User $user): int
    {
        $marked = 0;

        foreach (Notification::query()->whereIn('uuid', $uuids)->get() as $notification) {
            if (Gate::forUser($user)->allows('view', $notification)) {
                $this->notifications->markRead($notification, $user->id);
                $marked++;
            }
        }

        if ($marked > 0) {
            $this->bumpFeedVersion();
        }

        return $marked;
    }

    public function markAllRead(User $user, TenantContext $context): void
    {
        $this->notifications->markAllReadForUser($user->id, $context->role, (bool) $context->tenantUser->is_investor);
        $this->bumpFeedVersion();
    }

    public function acknowledge(Notification $notification, User $user): void
    {
        $this->notifications->acknowledge($notification, $user->id);
        $this->bumpFeedVersion();
    }

    /**
     * "Acknowledge all" on the emergency banner (owner, 2026-11-30).
     */
    public function acknowledgeAllEmergencies(User $user, TenantContext $context): int
    {
        $count = $this->notifications->acknowledgeAllEmergenciesForUser($user->id, $context->role, (bool) $context->tenantUser->is_investor);

        if ($count > 0) {
            $this->bumpFeedVersion();
        }

        return $count;
    }

    /**
     * The thing these notifications are about was dealt with — a voucher
     * decided, a complaint resolved, a run published — so they stop asking
     * anyone for anything: read and acknowledged for everyone, gone from the
     * badge, the banner and the phone (owner, 2026-11-30: "very noisy").
     * Call it BEFORE sending any notice about the outcome, so the outcome
     * notice itself stays unread.
     */
    public function resolveSource(string $sourceType, ?string $sourceUuid): int
    {
        if ($sourceUuid === null || $sourceUuid === '') {
            return 0;
        }

        $count = $this->notifications->resolveSource($sourceType, $sourceUuid);

        if ($count > 0) {
            $this->bumpFeedVersion();
        }

        return $count;
    }

    /**
     * Current per-tenant feed cache version (0 when never bumped).
     */
    private function feedVersion(): int
    {
        return (int) Cache::get(self::FEED_VERSION_KEY, 0);
    }

    /**
     * Invalidates every cached feedForUser() result for the active tenant.
     * Cache::add seeds the key first so the very first increment on a cold
     * cache store doesn't no-op.
     */
    private function bumpFeedVersion(): void
    {
        Cache::add(self::FEED_VERSION_KEY, 0);
        Cache::increment(self::FEED_VERSION_KEY);
    }

    /**
     * The branch of what a notification is about (branches v2 D12) — one
     * indexed lookup by uuid, across branches; null for company-wide sources
     * (opening balances, month closes) or none.
     */
    private function branchOfSource(?string $sourceType, ?string $sourceUuid): ?int
    {
        $model = match ($sourceType) {
            'voucher' => Voucher::class,
            'remittance' => Remittance::class,
            'arrears_adjustment' => ArrearsAdjustment::class,
            'complaint' => Complaint::class,
            'payment' => Payment::class,
            default => null,
        };

        if ($model === null || $sourceUuid === null) {
            return null;
        }

        $branchId = $model::query()->withoutGlobalScopes()->where('uuid', $sourceUuid)->value('branch_id');

        return $branchId !== null ? (int) $branchId : null;
    }
}
