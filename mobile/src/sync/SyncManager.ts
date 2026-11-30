import { AppState, type AppStateStatus } from 'react-native';
import NetInfo from '@react-native-community/netinfo';
import { acknowledgeNotification, fetchExpenseCategories, markNotificationsRead, pullChanges, pushChanges, uploadReceipt } from '../api/sync';
import { isNetworkError, isMaintenanceError, extractErrorMessage } from '../api/client';
import { upsertExpenseCategories } from '../db/categories';
import {
    getFailedPaymentsCount,
    getUnsentCancellations,
    markCancellationSent,
    getPaymentsAwaitingReceiptUpload,
    getQueuedPayments,
    getQueuedPaymentsCount,
    markPaymentFailed,
    markPaymentReceiptUploaded,
    markPaymentSynced,
    applyVerificationUpdates,
} from '../db/payments';
import {
    getBonRequestsAwaitingReceiptUpload,
    getFailedExpendituresCount,
    getQueuedExpenditures,
    getQueuedExpendituresCount,
    markBonReceiptDone,
    markExpenditureFailed,
    markExpenditureSynced,
} from '../db/expenditures';
import {
    getFailedComplaintsCount,
    getQueuedComplaints,
    getQueuedComplaintsCount,
    markComplaintFailed,
    markComplaintSynced,
} from '../db/complaints';
import { deleteCustomers, keepOnlyCustomers, upsertCustomers } from '../db/customers';
import { saveAreaSummary } from '../db/areaSummary';
import {
    getPendingAcknowledgements,
    getPendingReads,
    markAckConfirmed,
    markAckPending,
    markReadConfirmed,
    settleNotificationsOutsideFeed,
    upsertNotifications,
} from '../db/notifications';
import { refreshNotificationsState } from '../notifications/notificationStore';
import { clearLastSyncAt, getLastSyncAt, getOrCreateDeviceId, setLastSyncAt } from '../db/syncMeta';
import { patchSyncState } from './syncStore';
import { syncReceiptStock } from '../fieldReceipts/receiptStock';
import {
    applyInstallationDecisions,
    getFailedInstallationsCount,
    getQueuedInstallations,
    getQueuedInstallationsCount,
    markInstallationFailed,
    markInstallationSynced,
} from '../db/installations';
import { refreshFormData } from '../db/formCache';
import { refreshPrepaymentOffers } from '../api/prepaymentOffers';
import { OLD_SERVER_MESSAGE, serverAcceptsInstallations, type FieldInstallationItem } from '../utils/fieldInstallation';
import { isFinalUploadFailure, withJitter } from '../utils/syncTuning';
import type {
    SyncPushBonRequestItem,
    SyncPushComplaintItem,
    SyncPushPaymentCancellationItem,
    SyncPushPaymentItem,
    SyncPullNotificationItem,
} from '../types/api';

/**
 * Speaks the server's real sync protocol directly (POST /sync/push, GET
 * /sync/pull) — deliberately not a general bidirectional-replication
 * engine, per mobile-app-react-native.md §2. Owns its own trigger wiring
 * (AppState, NetInfo, a periodic timer) and retry backoff so the React
 * layer only needs to call `syncManager.start()` once and
 * `syncManager.syncNow('manual')` for an explicit pull-to-refresh /
 * sync-strip tap.
 *
 * Explicitly NOT built: OS-level background sync (Background
 * Fetch/WorkManager) — out of v1 scope per the design doc. The durable
 * local outbox makes "sync eventually happens" correct regardless of which
 * of the four in-foreground triggers fires next.
 */

// 5s / 15s / 45s / 2m / 5m — offline-sync-strategy.md §6's backoff table,
// applied only to whole-sync-attempt network failures (not per-item
// validation failures, which are surfaced immediately and retried on the
// next natural trigger instead of a tight timer loop). Each delay is spread
// ±20% (withJitter) so phones that lost the network together don't all
// retry in the same second. After the last step the periodic timer takes over.
const RETRY_SCHEDULE_MS = [5_000, 15_000, 45_000, 120_000, 300_000];

// Within the design doc's "5-10 min" periodic in-foreground window.
const PERIODIC_INTERVAL_MS = 5 * 60 * 1000;

class SyncManagerImpl {
    private started = false;
    private inFlight = false;
    /** A trigger arrived mid-cycle: run exactly one more cycle when this one ends. */
    private pendingRerun = false;
    /** Receipt photo uploads run apart from the main cycle so a slow 3G upload never holds up push/pull. */
    private uploadsInFlight = false;
    private isOnline = true;
    private retryAttempt = 0;
    private retryTimer: ReturnType<typeof setTimeout> | null = null;
    private periodicTimer: ReturnType<typeof setInterval> | null = null;
    private appStateSub: { remove: () => void } | null = null;
    private netInfoUnsub: (() => void) | null = null;
    private categoriesRefreshedThisSession = false;
    private formCacheRefreshedThisSession = false;

    start(): void {
        if (this.started) {
            return;
        }

        this.started = true;

        void this.refreshCategoriesOnce();

        this.netInfoUnsub = NetInfo.addEventListener((state) => {
            const wasOffline = !this.isOnline;
            this.isOnline = state.isConnected === true;
            patchSyncState({ isOnline: this.isOnline });

            if (wasOffline && this.isOnline) {
                void this.syncNow('reconnect');
            }
        });

        this.appStateSub = AppState.addEventListener('change', (next: AppStateStatus) => {
            if (next === 'active') {
                void this.syncNow('foreground');
            }
        });

        this.periodicTimer = setInterval(() => {
            void this.syncNow('periodic');
        }, PERIODIC_INTERVAL_MS);

        void this.refreshQueuedCounts();
        void this.syncNow('startup');
    }

    stop(): void {
        this.appStateSub?.remove();
        this.netInfoUnsub?.();

        if (this.periodicTimer) {
            clearInterval(this.periodicTimer);
        }

        if (this.retryTimer) {
            clearTimeout(this.retryTimer);
        }

        this.started = false;
    }

    /**
     * Before the account on this phone changes (sign-out, or someone else
     * signing in): no timer left, and no cycle or upload still running —
     * one that finished after the switch would carry the previous person's
     * records under the next person's sign-in. Waits for a running cycle
     * rather than cutting it off mid-request.
     */
    async stopAndSettle(): Promise<void> {
        this.stop();
        this.pendingRerun = false;
        this.retryAttempt = 0;

        const deadline = Date.now() + 60_000;

        while ((this.inFlight || this.uploadsInFlight) && Date.now() < deadline) {
            await new Promise((resolve) => setTimeout(resolve, 100));
        }

        // The next session fetches its own categories and form lists.
        this.categoriesRefreshedThisSession = false;
        this.formCacheRefreshedThisSession = false;
    }

    /**
     * expense_categories comes from the plain GET /resources/categories
     * REST endpoint, NOT from pull() — confirmed SyncService::pull() only
     * returns customers/payments. Refreshed opportunistically once per
     * session per mobile-app-react-native.md §2, not on every sync tick.
     */
    private async refreshCategoriesOnce(): Promise<void> {
        if (this.categoriesRefreshedThisSession) {
            return;
        }

        try {
            const response = await fetchExpenseCategories();
            await upsertExpenseCategories(response.data);
            this.categoriesRefreshedThisSession = true;
        } catch {
            // Best-effort — a stale/empty local category list is a minor
            // inconvenience, not a correctness problem, and this will
            // retry on the next app start (or could be retried from a
            // future manual trigger without re-guarding the flag).
        }
    }

    /**
     * Fire-and-forget nudge implementing the design doc's "immediately
     * after each local write (if online)" trigger (§2) — call this right
     * after insertLocalPayment()/insertLocalExpenditure() so a just-queued
     * item gets a shot at syncing near-instantly instead of waiting for the
     * next foreground/periodic/reconnect trigger. This is what lets Record
     * Payment's confirmation badge legitimately flip from amber to green
     * within the same screen visit; see mobile-app-react-native.md §5 — the
     * badge must still start amber unconditionally, this only ever
     * accelerates a possible flip, never guarantees one. No-op while
     * offline; if a sync is already running, syncNow() queues exactly one
     * follow-up cycle so this write is never silently skipped.
     */
    notifyLocalWrite(): void {
        if (this.isOnline) {
            void this.syncNow('local-write');
        }
    }

    async refreshQueuedCounts(): Promise<void> {
        const [
            queuedPayments,
            queuedExpenditures,
            queuedComplaints,
            queuedInstallations,
            failedPayments,
            failedExpenditures,
            failedComplaints,
            failedInstallations,
        ] = await Promise.all([
            getQueuedPaymentsCount(),
            getQueuedExpendituresCount(),
            getQueuedComplaintsCount(),
            getQueuedInstallationsCount(),
            getFailedPaymentsCount(),
            getFailedExpendituresCount(),
            getFailedComplaintsCount(),
            getFailedInstallationsCount(),
        ]);

        patchSyncState({
            queuedCount: queuedPayments + queuedExpenditures + queuedComplaints + queuedInstallations,
            failedCount: failedPayments + failedExpenditures + failedComplaints + failedInstallations,
        });
    }

    /**
     * One sync cycle. The critical, cheap steps (push, pull, acknowledgements)
     * run first; receipt photo uploads are then started in the background
     * (startReceiptUploads) so a slow upload never delays the next push/pull.
     *
     * A trigger that arrives while a cycle is running (a local write, a
     * reconnect, a manual tap) is not dropped: it sets `pendingRerun`, and
     * exactly one more cycle runs as soon as the current one finishes.
     */
    async syncNow(trigger: string): Promise<void> {
        if (this.inFlight) {
            this.pendingRerun = true;

            return;
        }

        this.inFlight = true;
        let succeeded = false;

        try {
            await this.push();
            await this.flushPendingReads();
            await this.pull();
            await this.flushPendingAcknowledgements();
            this.startReceiptUploads();
            await this.refreshReceiptStock();
            await this.refreshFormCache();

            succeeded = true;

            this.retryAttempt = 0;

            if (this.retryTimer) {
                clearTimeout(this.retryTimer);
                this.retryTimer = null;
            }

            patchSyncState({ lastError: null });
        } catch (error) {
            if (isNetworkError(error) || isMaintenanceError(error)) {
                // Expected/normal — no lastError surfaced, this is the
                // calm "offline, queuing" path, not an error state. A
                // platform maintenance window is treated the same way: the
                // maintenance banner explains it.
                this.scheduleRetry();
            } else {
                patchSyncState({ lastError: extractErrorMessage(error, `Sync failed (${trigger}).`) });
                this.scheduleRetry();
            }
        } finally {
            patchSyncState({ syncingProgress: null });
            await this.refreshQueuedCounts();
            this.inFlight = false;
        }

        // A failed cycle already has a backoff retry scheduled; only rerun
        // straight away after a successful one, so a dead network isn't
        // hammered in a tight loop.
        if (this.pendingRerun) {
            this.pendingRerun = false;

            if (succeeded) {
                void this.syncNow('rerun');
            }
        }
    }

    /**
     * Called directly by the emergency interrupt screen's Acknowledge
     * button (app/emergency.tsx) — attempts the real online action
     * immediately rather than waiting for the next sync tick, since an
     * emergency broadcast is exactly the case where "wait up to 5 minutes
     * for the periodic timer" is too slow. Falls back to queuing
     * (ack_pending=1) on any failure, network or otherwise; the regular
     * sync cycle's flushPendingAcknowledgements() retries it from there.
     * Never throws — the caller only needs to know whether it confirmed
     * immediately or was queued, to show the right confirmation copy.
     */
    async acknowledgeEmergency(uuid: string): Promise<'confirmed' | 'queued'> {
        try {
            const result = await acknowledgeNotification(uuid);
            await markAckConfirmed(uuid, result.acknowledged_at);
            await refreshNotificationsState();

            return 'confirmed';
        } catch {
            await markAckPending(uuid);
            await refreshNotificationsState();

            return 'queued';
        }
    }

    /**
     * Forces a full re-pull of every eligible customer, instead of the
     * normal delta pull scoped to `updated_at >= last_sync_at`. Exists
     * because that delta filter (SyncService::upsertedCustomers()) is blind
     * to any customer whose cached `total_arrears`/`credit` went stale
     * without the customer row's own `updated_at` changing — which is
     * exactly what happens when a manuscript is recalculated, corrected, or
     * (as in the 2026-08-28 incident) deleted directly against the
     * database: no `$touches` relationship exists from Manuscript back to
     * Customer, so none of that ever bumps `customers.updated_at`. A normal
     * "Sync Now" (syncNow('manual')) does NOT fix this — it still reads the
     * persisted `last_sync_at` watermark unchanged, so a customer whose own
     * row wasn't independently touched stays permanently excluded from
     * every future delta pull until something else touches it.
     *
     * This is the one thing that actually fixes it client-side: clear the
     * watermark so the next pull's `$sinceAt` is null, which makes
     * `upsertedCustomers()` return every zone-scoped customer unconditionally
     * (`->when($sinceAt, ...)` is simply skipped), re-populating this
     * device's cache with current server truth regardless of what did or
     * didn't touch `updated_at`. Safe to call anytime: `upsertCustomers()`
     * is a plain `ON CONFLICT DO UPDATE` upsert (src/db/customers.ts), never
     * a delete-then-insert, and a zone is only low hundreds of customers
     * (mobile-app-react-native.md §2), so this is a cheap, low-risk network
     * call, not a heavy resync. Queued/failed payments and expenditures are
     * untouched — only the customers-pull watermark is reset, push() and
     * everything else in this same syncNow() cycle behaves exactly as
     * normal.
     */
    async forceFullResync(): Promise<void> {
        await clearLastSyncAt();
        await this.syncNow('manual-full-refresh');
    }

    private scheduleRetry(): void {
        if (this.retryTimer || this.retryAttempt >= RETRY_SCHEDULE_MS.length) {
            return;
        }

        const delay = withJitter(RETRY_SCHEDULE_MS[this.retryAttempt]);
        this.retryAttempt += 1;

        this.retryTimer = setTimeout(() => {
            this.retryTimer = null;
            void this.syncNow('retry');
        }, delay);
    }

    private async push(): Promise<void> {
        const [queuedPayments, queuedExpenditures, queuedComplaints, queuedInstallations, cancellations] = await Promise.all([
            getQueuedPayments(),
            getQueuedExpenditures(),
            getQueuedComplaints(),
            getQueuedInstallations(),
            getUnsentCancellations(),
        ]);

        const total = queuedPayments.length + queuedExpenditures.length + queuedComplaints.length + queuedInstallations.length + cancellations.length;

        if (total === 0) {
            return;
        }

        patchSyncState({
            syncingProgress: { done: 0, total },
        });

        const deviceId = await getOrCreateDeviceId();
        const lastSyncAt = await getLastSyncAt();

        const paymentItems: SyncPushPaymentItem[] = queuedPayments.map((payment) => ({
            local_uuid: payment.local_uuid,
            customer_uuid: payment.customer_uuid,
            amount: payment.amount,
            credit: payment.credit,
            frequency: payment.frequency,
            months: payment.months,
            // SQLite stores this as 0/1; coerce for the JSON payload.
            clear_arrears_first: !!payment.clear_arrears_first,
            created_at: payment.created_at,
            // Cash controls (docs/plans/cash-controls.md): how they paid, and
            // the system-issued receipt this phone printed, which the server
            // checks before it stores the payment.
            method: payment.method ?? 'cash',
            method_reference: payment.method_reference,
            receipt_number: payment.receipt_number,
            security_code: payment.security_code,
            receipt_issued_at: payment.receipt_issued_at,
            // A second payment this month the agent confirmed (else the server flags it "unconfirmed").
            duplicate_reason: payment.duplicate_reason ?? null,
            duplicate_note: payment.duplicate_note ?? null,
            // A prepayment offer sold in the field (the server re-checks it).
            prepayment_offer_uuid: payment.prepayment_offer_uuid ?? null,
        }));

        // "Request a bon" (docs/plans/expenditures-and-spending-controls.md):
        // every queued row — including one an older build saved as an
        // expense — goes up as a bon request and waits for approval.
        const bonRequestItems: SyncPushBonRequestItem[] = queuedExpenditures.map((row) => ({
            local_uuid: row.local_uuid,
            category_uuid: row.category_uuid,
            amount: row.amount,
            payee_name: row.payee_name ?? 'Not stated',
            purpose: row.description?.trim() || 'Expense recorded on the phone',
            needed_on: row.spent_at,
            from_collections: row.from_collections === 1,
            created_at: row.created_at,
        }));

        // complaint-desk.md section 7 — third create-only sync entity type,
        // exact same push shape as payments/expenditures above.
        const complaintItems: SyncPushComplaintItem[] = queuedComplaints.map((complaint) => ({
            local_uuid: complaint.local_uuid,
            category: complaint.category,
            title: complaint.title,
            description: complaint.description ?? '',
            urgent: complaint.urgent === 1,
            customer_uuid: complaint.customer_uuid,
            created_at: complaint.created_at,
        }));

        // Customers registered in the field, offline (installation phase 3)
        // — the server applies them before payments, so a payment recorded
        // for one of them in the same push finds the customer.
        const installationItems: FieldInstallationItem[] = queuedInstallations.map((row) => JSON.parse(row.payload) as FieldInstallationItem);

        // Payments cancelled here before they synced: the server cancels their
        // receipt numbers, or asks the office if one reached it after all.
        const cancellationItems: SyncPushPaymentCancellationItem[] = cancellations.map((row) => ({
            local_uuid: row.local_uuid,
            receipt_number: row.receipt_number ?? null,
            reason: row.cancel_reason ?? 'Cancelled on the phone',
        }));

        const response = await pushChanges({
            device_id: deviceId,
            last_sync_at: lastSyncAt,
            changes: {
                payments: paymentItems,
                bon_requests: bonRequestItems,
                complaints: complaintItems,
                ...(installationItems.length > 0 ? { installations: installationItems } : {}),
                ...(cancellationItems.length > 0 ? { payment_cancellations: cancellationItems } : {}),
            },
        });

        // An older server silently drops the channel: keep the
        // registrations on the phone (retried every sync) and say why.
        if (installationItems.length > 0 && !serverAcceptsInstallations(response.results)) {
            await Promise.all(installationItems.map((item) => markInstallationFailed(item.local_uuid, OLD_SERVER_MESSAGE)));
        }

        await Promise.all([
            ...response.results.payments.map((result) =>
                result.status === 'synced' && result.server_uuid
                    ? markPaymentSynced(result.local_uuid, result.server_uuid)
                    : markPaymentFailed(result.local_uuid, result.error ?? 'Sync failed'),
            ),
            ...(response.results.bon_requests ?? []).map((result) =>
                result.status === 'synced' && result.server_uuid
                    ? markExpenditureSynced(result.local_uuid, result.server_uuid, result.number ?? null)
                    : markExpenditureFailed(result.local_uuid, result.error ?? 'Sync failed'),
            ),
            ...response.results.complaints.map((result) =>
                result.status === 'synced' && result.server_uuid
                    ? markComplaintSynced(result.local_uuid, result.server_uuid)
                    : markComplaintFailed(result.local_uuid, result.error ?? 'Sync failed'),
            ),
            ...(response.results.installations ?? []).map((result) =>
                result.status === 'synced'
                    ? markInstallationSynced(result.local_uuid, result.activation, result.possible_duplicate)
                    : markInstallationFailed(result.local_uuid, result.error ?? 'Sync failed'),
            ),
            // A failed one (or an older server that ignores them) is sent again next sync.
            ...(response.results.payment_cancellations ?? [])
                .filter((result) => result.status !== 'failed')
                .map((result) => markCancellationSent(result.local_uuid)),
        ]);

        patchSyncState({
            syncingProgress: {
                done:
                    response.results.payments.length +
                    (response.results.bon_requests ?? []).length +
                    response.results.complaints.length +
                    (response.results.installations ?? []).length,
                total,
            },
        });
    }

    private async pull(): Promise<void> {
        const since = await getLastSyncAt();
        const response = await pullChanges(since);

        await upsertCustomers(response.changes.customers.upserted);
        await deleteCustomers(response.changes.customers.deleted);

        // Customers who left this person's area, and the server's area
        // figures for Home (owner, 2026-11-02 — absent from older servers).
        if (response.changes.customers.in_scope !== undefined) {
            await keepOnlyCustomers(response.changes.customers.in_scope);
        }

        if (response.summary !== undefined) {
            await saveAreaSummary(response.summary, response.synced_at);
        }
        await applyVerificationUpdates(response.changes.payments.verified, 'verified');
        await applyVerificationUpdates(response.changes.payments.rejected, 'rejected');
        // The office's decision on this user's field registrations (phase 3).
        await applyInstallationDecisions(response.changes.installations ?? []);

        // in-app-notifications.md section 6 / complaint-desk.md section 7 —
        // `items` (this user's recent feed) and `emergency` (every
        // currently-unacknowledged emergency, not bounded by the same
        // limit as `items`) can overlap; dedupe by uuid before writing so
        // upsertNotifications() never runs the same row twice in one pull.
        const notificationsByUuid = new Map<string, SyncPullNotificationItem>();
        for (const item of [...response.changes.notifications.items, ...response.changes.notifications.emergency]) {
            notificationsByUuid.set(item.uuid, item);
        }
        await upsertNotifications(Array.from(notificationsByUuid.values()));
        // The server only sends the newest few: anything older this phone
        // still holds as unread would otherwise stay on the badge forever,
        // whatever was read on the web or resolved since (owner, 2026-11-30).
        await settleNotificationsOutsideFeed(Array.from(notificationsByUuid.keys()));

        await setLastSyncAt(response.synced_at);

        patchSyncState({ lastSyncAt: response.synced_at });
        await refreshNotificationsState();
    }

    /**
     * Tells the server which notifications were read on this phone, so they
     * stay read after signing in again or on the web (2026-11-02). Best
     * effort: still pending, it is retried on the next sync.
     */
    private async flushPendingReads(): Promise<void> {
        const pending = (await getPendingReads()).slice(0, 100);

        if (pending.length === 0) {
            return;
        }

        try {
            await markNotificationsRead(pending);
            await markReadConfirmed(pending);
        } catch {
            // Offline or a passing server error — retried next sync.
        }
    }

    /**
     * Retries every locally-queued Acknowledge action (complaint-desk.md
     * section 7: "if offline when the agent tries to acknowledge, queue it
     * and confirm once connectivity returns, don't silently drop it").
     * Runs after push()/pull() in the same sync cycle, mirroring
     * uploadPendingReceipts()'s placement and per-item best-effort
     * try/catch — one failed acknowledge retry must never fail the whole
     * sync attempt or block the others.
     */
    private async flushPendingAcknowledgements(): Promise<void> {
        const pending = await getPendingAcknowledgements();

        if (pending.length === 0) {
            return;
        }

        let anyConfirmed = false;

        for (const notification of pending) {
            try {
                const result = await acknowledgeNotification(notification.uuid);
                await markAckConfirmed(notification.uuid, result.acknowledged_at);
                anyConfirmed = true;
            } catch {
                // Swallowed deliberately — still offline, or a transient
                // server error. Stays ack_pending=1 and is retried on the
                // next sync cycle; the persistent banner keeps reflecting
                // "queued" until this succeeds.
            }
        }

        if (anyConfirmed) {
            await refreshNotificationsState();
        }
    }

    /**
     * Installation phase 3: caches zones, the service catalogue and the
     * installation options so Add Customer works offline. Once per session
     * (the form refreshes them itself whenever it opens online); best
     * effort, never fails the sync.
     */
    private async refreshFormCache(): Promise<void> {
        if (this.formCacheRefreshedThisSession) {
            return;
        }

        try {
            await refreshFormData();
            // Prepayment offers, for selling one offline on Record Payment.
            await refreshPrepaymentOffers();
            this.formCacheRefreshedThisSession = true;
        } catch {
            // Swallowed deliberately — retried on the next sync.
        }
    }

    /**
     * Cash controls: registers this phone for receipts on first sync and
     * draws its system-issued receipt numbers (src/fieldReceipts). Best
     * effort, like uploadPendingReceipts() — a failure (no permission to
     * record payments, a server hiccup) must never fail the sync; the phone
     * simply keeps the numbers it already has until the next cycle.
     */
    private async refreshReceiptStock(): Promise<void> {
        try {
            await syncReceiptStock();
        } catch {
            // Swallowed deliberately — see doc comment above.
        }
    }

    /**
     * Kicks off uploadPendingReceipts() without awaiting it. At most one
     * upload pass runs at a time; a cycle that ends while one is still going
     * leaves it to finish, and anything it missed is picked up next cycle.
     */
    private startReceiptUploads(): void {
        if (this.uploadsInFlight) {
            return;
        }

        this.uploadsInFlight = true;

        void this.uploadPendingReceipts()
            .catch(() => {
                // Per-item errors are handled inside; this only keeps a
                // local DB read failure from becoming an unhandled rejection.
            })
            .finally(() => {
                this.uploadsInFlight = false;
            });
    }

    /**
     * Uploads receipt photos for payments that have already synced (real
     * server_uuid) but whose captured local photo hasn't been pushed yet —
     * per offline-sync-strategy.md §4.4, this is always a separate
     * multipart request addressed by entity_type+entity_uuid, never bundled
     * into push()'s payload. Started after push()/pull() so a payment that
     * just synced THIS cycle is picked up in the same cycle rather than
     * waiting for the next trigger — but in the background (see
     * startReceiptUploads()), so it never blocks the cycle itself.
     *
     * Best-effort and per-item: one failed upload (still-offline receipt,
     * a transient 500) must never fail the whole sync attempt or block
     * other items — the payment itself is already safely synced either
     * way, so a stuck receipt is an inconvenience, not lost cash. Left
     * with receipt_server_path still NULL on a retryable failure (offline,
     * timeout, 5xx) so the next cycle retries it automatically. A 413/422
     * means the server will never take this file, so it is dropped
     * (receipt_server_path = '') instead of being re-sent every sync forever.
     */
    private async uploadPendingReceipts(): Promise<void> {
        const pending = await getPaymentsAwaitingReceiptUpload();

        for (const payment of pending) {
            if (!payment.server_uuid || !payment.receipt_local_uri) {
                continue;
            }

            try {
                const result = await uploadReceipt('payment', payment.server_uuid, payment.receipt_local_uri);
                await markPaymentReceiptUploaded(payment.local_uuid, result.receipt_url);
            } catch (error) {
                const status = (error as { response?: { status?: number } })?.response?.status;

                if (isFinalUploadFailure(status)) {
                    console.warn(`Receipt photo for payment ${payment.local_uuid} refused by the server (HTTP ${status}); not retrying.`);
                    await markPaymentReceiptUploaded(payment.local_uuid, '');
                }
                // Anything else is swallowed deliberately — see doc comment above.
            }
        }

        // A bon request's receipt photo: only its requester, only while the
        // bon is still pending. Once the server refuses for good (403, or
        // 413/422 for a file it will never accept), stop retrying.
        const pendingBonReceipts = await getBonRequestsAwaitingReceiptUpload();

        for (const bon of pendingBonReceipts) {
            if (!bon.server_uuid || !bon.receipt_local_uri) {
                continue;
            }

            try {
                const result = await uploadReceipt('voucher', bon.server_uuid, bon.receipt_local_uri);
                await markBonReceiptDone(bon.local_uuid, result.receipt_url);
            } catch (error) {
                const status = (error as { response?: { status?: number } })?.response?.status;

                if (status === 403 || isFinalUploadFailure(status)) {
                    console.warn(`Receipt photo for bon ${bon.local_uuid} refused by the server (HTTP ${status}); not retrying.`);
                    await markBonReceiptDone(bon.local_uuid, '');
                }
            }
        }
    }
}

export const syncManager = new SyncManagerImpl();
