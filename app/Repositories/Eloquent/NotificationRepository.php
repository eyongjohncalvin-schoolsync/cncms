<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Repositories\Contracts\NotificationRepositoryInterface;
use App\Support\TenantContext;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class NotificationRepository implements NotificationRepositoryInterface
{
    /** Days an unacknowledged emergency keeps its banner. */
    public const int EMERGENCY_DAYS = 7;

    public function create(array $attributes): Notification
    {
        return Notification::query()->create($attributes);
    }

    public function recentForUser(int $userId, string $role, bool $isInvestor, int $limit): Collection
    {
        return $this->audienceScope(Notification::query(), $userId, $role, $isInvestor)
            ->addSelect([
                'recipient_read_at' => NotificationRecipient::query()
                    ->select('read_at')
                    ->whereColumn('notification_id', 'notifications.id')
                    ->where('user_id', $userId)
                    ->limit(1),
                'recipient_acknowledged_at' => NotificationRecipient::query()
                    ->select('acknowledged_at')
                    ->whereColumn('notification_id', 'notifications.id')
                    ->where('user_id', $userId)
                    ->limit(1),
            ])
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }

    public function unreadCountForUser(int $userId, string $role, bool $isInvestor): int
    {
        // Unread = no read stamp for this person (an acknowledge-only row is
        // still unread), and its cause not yet dealt with (resolved_at).
        return $this->audienceScope(Notification::query(), $userId, $role, $isInvestor)
            ->whereNull('resolved_at')
            ->whereDoesntHave('recipients', fn (Builder $q) => $q->where('user_id', $userId)->whereNotNull('read_at'))
            ->count();
    }

    public function unacknowledgedEmergenciesForUser(int $userId, string $role, bool $isInvestor): Collection
    {
        return $this->emergencyScope($userId, $role, $isInvestor)
            ->where(function (Builder $query) use ($userId) {
                $query->whereDoesntHave('recipients', fn (Builder $q) => $q->where('user_id', $userId))
                    ->orWhereHas('recipients', fn (Builder $q) => $q->where('user_id', $userId)->whereNull('acknowledged_at'));
            })
            ->orderByDesc('created_at')
            ->get();
    }

    public function acknowledgeAllEmergenciesForUser(int $userId, string $role, bool $isInvestor): int
    {
        $acknowledged = 0;

        foreach ($this->unacknowledgedEmergenciesForUser($userId, $role, $isInvestor) as $notification) {
            $this->acknowledge($notification, $userId);
            $this->markRead($notification, $userId);
            $acknowledged++;
        }

        return $acknowledged;
    }

    /**
     * Emergencies that still demand attention: not dealt with, and recent —
     * an emergency nobody acknowledged a week later has stopped being one
     * (owner, 2026-11-30: old banners kept coming back at every sign-in).
     */
    private function emergencyScope(int $userId, string $role, bool $isInvestor): Builder
    {
        return $this->audienceScope(Notification::query(), $userId, $role, $isInvestor)
            ->where('severity', 'emergency')
            ->whereNull('resolved_at')
            ->where('created_at', '>=', now()->subDays(self::EMERGENCY_DAYS));
    }

    public function resolveSource(string $sourceType, string $sourceUuid): int
    {
        return Notification::query()
            ->where('source_type', $sourceType)
            ->where('source_uuid', $sourceUuid)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now()]);
    }

    public function markRead(Notification $notification, int $userId): void
    {
        $recipient = NotificationRecipient::query()->firstOrNew([
            'notification_id' => $notification->id,
            'user_id' => $userId,
        ]);

        if ($recipient->read_at === null) {
            $recipient->read_at = now();
        }

        $recipient->save();
    }

    public function markAllReadForUser(int $userId, string $role, bool $isInvestor): int
    {
        $now = now();

        // Rows that exist without a read stamp (an acknowledge came first).
        $stamped = NotificationRecipient::query()
            ->where('user_id', $userId)
            ->whereNull('read_at')
            ->whereIn('notification_id', $this->audienceScope(Notification::query(), $userId, $role, $isInvestor)->select('id'))
            ->update(['read_at' => $now, 'updated_at' => $now]);

        $unreadIds = $this->audienceScope(Notification::query(), $userId, $role, $isInvestor)
            ->whereDoesntHave('recipients', fn (Builder $q) => $q->where('user_id', $userId))
            ->pluck('id');

        if ($unreadIds->isEmpty()) {
            return $stamped;
        }

        NotificationRecipient::query()->insert(
            $unreadIds->map(fn (int $id): array => [
                'notification_id' => $id,
                'user_id' => $userId,
                'read_at' => $now,
                'acknowledged_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all()
        );

        return $stamped + $unreadIds->count();
    }

    public function acknowledge(Notification $notification, int $userId): void
    {
        $recipient = NotificationRecipient::query()->firstOrNew([
            'notification_id' => $notification->id,
            'user_id' => $userId,
        ]);

        if ($recipient->acknowledged_at === null) {
            $recipient->acknowledged_at = now();
        }
        $recipient->save();
    }

    /**
     * Every notification whose audience includes this user: broadcast to
     * everyone, broadcast directly to them, or broadcast to a role they
     * hold — including the investor special case (recipient_role =
     * 'investor' matched against $isInvestor, not against $role, since
     * there is no 'investor' value in the tenant_users.role enum — see
     * rbac-permissions.md section 7 and App\Models\Notification::
     * matchesAudience(), which this mirrors at the query level).
     */
    private function audienceScope(Builder $query, int $userId, string $role, bool $isInvestor): Builder
    {
        // Branches v2 D12: a fenced viewer gets their branch's notifications and
        // company-wide ones (branch_id null) — never another branch's. Mirrors
        // Notification::matchesAudience()'s $fenceBranchId. Feeds are only ever
        // built for the current request's user, whose fence is bound here.
        $context = app()->bound(TenantContext::class) ? app(TenantContext::class) : null;

        if ($context?->isFenced()) {
            $query->where(fn (Builder $q) => $q->whereNull('branch_id')->orWhere('branch_id', $context->branchId));
        }

        return $query->where(function (Builder $q) use ($userId, $role, $isInvestor) {
            $q->where('broadcast_scope', 'all')
                ->orWhere(fn (Builder $inner) => $inner->where('broadcast_scope', 'user')->where('recipient_user_id', $userId))
                // 'investor' is excluded here even though $role itself can
                // never literally be 'investor' in practice (no such
                // tenant_users.role enum value exists) — kept explicit so
                // this stays correct even if that guarantee ever changes,
                // and to mirror App\Models\Notification::matchesAudience()
                // exactly rather than relying on an assumption from outside
                // this class.
                ->orWhere(fn (Builder $inner) => $inner->where('broadcast_scope', 'role')->where('recipient_role', $role)->where('recipient_role', '!=', 'investor'));

            if ($isInvestor) {
                $q->orWhere(fn (Builder $inner) => $inner->where('broadcast_scope', 'role')->where('recipient_role', 'investor'));
            }
        });
    }
}
