/**
 * The 5 built-in system role names. Since RBAC v2 Wave 3 a tenant can also
 * define custom roles, so a membership row's `role` (TenantUserRow.role) is
 * a plain `string`, not this union — this alias is kept only for the places
 * that still specifically mean "one of the built-ins".
 */
export type Role = 'super' | 'admin' | 'manager' | 'agent' | 'worker';

/** The website's light/dark choice; `system` follows the device. */
export type ThemeChoice = 'light' | 'dark' | 'system';

export interface AuthUser {
    uuid: string;
    name: string;
    username: string;
    email: string;
    /**
     * The user's role NAME — a built-in (`Role`) or, since RBAC v2 Wave 3,
     * a tenant-defined custom role, so this is a plain `string`, not the
     * `Role` union. Display only (RoleBadge, Users Control Center); every
     * real access decision goes through `permissions` below, resolved from
     * the per-tenant role→permission matrix.
     */
    role: string | null;
    /** Platform-wide flag, independent of role/tenant — see EnsureLandlord. */
    is_landlord: boolean;
    /** Light / Dark / Match my device (wave 7) — the header switch. */
    ui_theme: ThemeChoice;
    /** Fenced to one branch (branches v2) — not merely viewing one via the switcher. */
    branch_fenced: boolean;
    /** Their role is limited to their own zones (a role setting). */
    zone_limited?: boolean;
    /** May record payments though their role can't (per-person grant). */
    can_record_payments?: boolean;
    /**
     * Tenant-scoped Investor tier flag (tenant_users.is_investor) — see
     * App\Policies\ReportPolicy::view()'s docblock. Display hint only:
     * Reports/Index.tsx reads this to select InvestorLayout instead of
     * AppLayout; the server-side gate is ReportPolicy, not this flag.
     */
    is_investor: boolean;
    /**
     * RBAC v2 (docs/plans/rbac-v2-configurable-roles.md): the permission
     * strings this user's role grants, or `['*']` for a super role. Shared
     * by HandleInertiaRequests::share(). Since Wave 4 this is what drives
     * AppNav visibility and every client-side `can*` affordance — see
     * `buildVisibleNavItems` and the per-page permission checks.
     */
    permissions: string[];
}

export interface ImportFailedRow {
    row: number;
    reason: string;
}

/**
 * Row-level report from a bulk zone/customer import
 * (App\Services\ZoneImportService / CustomerImportService), flashed by
 * ZoneController::import()/CustomerController::import() alongside the
 * plain success/error string below.
 */
export interface ImportReport {
    type: 'zones' | 'customers';
    succeeded_count: number;
    failed_count: number;
    failed: ImportFailedRow[];
}

export type NotificationSeverity = 'info' | 'warning' | 'urgent' | 'emergency';

/**
 * One in-app notification, shaped by App\Http\Resources\NotificationResource
 * — see .claude/skills/cncms-context/references/in-app-notifications.md.
 * `read_at`/`acknowledged_at` are the CURRENT user's own state for this
 * notification, not global state (in-app-notifications.md section 5):
 * read is set passively when opened in the bell dropdown, acknowledged is
 * only ever set by an explicit "Acknowledge" action and never implied by
 * read.
 */
export interface AppNotification {
    uuid: string;
    type: string;
    severity: NotificationSeverity;
    title: string;
    body: string;
    link: string | null;
    source_type: string | null;
    source_uuid: string | null;
    created_at: string;
    read_at: string | null;
    acknowledged_at: string | null;
}

/**
 * Shared `notifications` prop (App\Http\Middleware\HandleInertiaRequests,
 * App\Services\NotificationService::feedForUser()) — null when there's no
 * authenticated tenant-scoped user, matching `auth.user`. Refreshed every
 * poll tick by AppLayout's usePoll(20000, { only: ['notifications'] }).
 */
export interface NotificationsFeed {
    items: AppNotification[];
    unread_count: number;
    /** Unacknowledged severity: 'emergency' notifications — drives the persistent banner. */
    emergency: AppNotification[];
}

export interface PageProps {
    auth: {
        user: AuthUser | null;
    };
    /**
     * The logged-in user's tenant company name — for the app chrome only.
     * `null` on the public auth pages (which are platform-branded, never
     * tenant-branded). Set by HandleInertiaRequests::share().
     */
    company: { name: string | null; logo_url: string | null } | null;
    /**
     * Resolved locale for this request ('en' | 'fr'), set by
     * App\Http\Middleware\ResolveLocale and shared by
     * HandleInertiaRequests::share(). Fed into i18next at bootstrap (see
     * resources/tsx/app.tsx) — components read the active language via
     * useTranslation() instead of this prop directly.
     */
    locale: string;
    flash: {
        success?: string | null;
        error?: string | null;
        import?: ImportReport | null;
        /** wa.me deep link flashed by the receipt "Send via WhatsApp" action. */
        whatsapp_url?: string | null;
    };
    notifications: NotificationsFeed | null;
    /** Running or next scheduled platform maintenance window, else null. */
    maintenance: MaintenanceNotice | null;
    /** Set while a landlord is logged in as this user (App\Support\Impersonation). */
    impersonation: { impersonator: string | null; user: string } | null;
    /** Free demo countdown (admins, last 30 days) or the read-only notice once it ended. */
    demo: DemoNotice | null;
    /** Service contract version the company still has to sign (super/admin only). */
    contractPending: number | null;
    /**
     * Branch switcher (branches v2): set only for a user not fenced to a
     * branch, once the company has 2+ branches. `current` null = all branches.
     */
    branchView: BranchView | null;
    [key: string]: unknown;
}

export interface BranchView {
    branches: { uuid: string; name: string; is_headquarters: boolean }[];
    current: string | null;
}

/** HandleInertiaRequests::demoNotice(). `ends_on` is the demo's last day (Y-m-d). */
export interface DemoNotice {
    ends_on: string;
    days_left: number;
    read_only: boolean;
    phone: string;
    whatsapp: string;
}

/** App\Models\MaintenanceWindow::toNotice(). Times are ISO-8601. */
export interface MaintenanceNotice {
    id: number;
    starts_at: string;
    ends_at: string;
    message: string | null;
    active: boolean;
}

/** App\Http\Controllers\Landlord\ActivityController::shape(). */
export interface LandlordActivityEntry {
    id: number;
    action: string;
    summary: string;
    subject_type: 'tenant' | 'maintenance' | 'user' | null;
    subject_id: string | null;
    details: Record<string, unknown> | null;
    /** null = done from the command line. */
    user: string | null;
    ip_address: string | null;
    created_at: string | null;
}

/** A row on the landlord maintenance screen. */
export interface LandlordMaintenanceWindow extends MaintenanceNotice {
    status: 'scheduled' | 'active' | 'finished' | 'cancelled';
    created_by: string | null;
    cancelled_at: string | null;
    ended_at: string | null;
}

/**
 * One crumb in AppLayout's `breadcrumbs` trail (e.g. "Home / Customers /
 * John Doe"). All but the last item are rendered as links — omit `href` on
 * the final/current-page item so it renders as plain (non-link) text.
 * Contract is fixed across all pages; see components/ui/Breadcrumb.tsx.
 */
export interface BreadcrumbItem {
    label: string;
    href?: string;
}

export interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

export interface PaginatedResponse<T> {
    data: T[];
    links: PaginationLink[];
    meta: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
    };
}

export type CustomerStatus = 'active' | 'passive' | 'disconnected' | 'suspended';
export type CustomerLevel = 'normal' | 'Vip' | 'Operator';
export type SuspendReason = 'tv_problem' | 'poor_service' | 'customer_request' | 'zone_transfer' | 'other';

export interface Zone {
    uuid: string;
    name: string;
    customer_count?: number;
    /** Active agents currently assigned to this zone. Populated on Agents/Index for the "Change Zone" quick action. */
    agent_count?: number;
    /** Names of the active agents counted in agent_count, in the same order. */
    agent_names?: string[];
    branch_uuid?: string | null;
    branch_name?: string | null;
    /** The zone's responsible collector (Zones list only); null when it has none. */
    collector_name?: string | null;
}

export interface Branch {
    uuid: string;
    name: string;
    is_headquarters?: boolean;
    zone_count?: number;
}

export type PreferredChannel = 'whatsapp' | 'email' | 'print';

export interface Customer {
    uuid: string;
    name: string;
    phone: string | null;
    /** Present where CustomerController::shapeCustomer() supplies it. */
    email?: string | null;
    /** Where receipts go — WhatsApp (default), email, or handed over printed. */
    preferred_channel?: PreferredChannel;
    zone_uuid: string;
    zone_name: string;
    bill: string;
    others: string;
    level: CustomerLevel;
    /** "Bill this VIP" — a VIP is not billed unless ticked (owner, 2026-11-01). */
    vip_billed?: boolean;
    status: CustomerStatus;
    /** 'pending' = registered in the field, awaiting the office (installation phase 3). */
    activation_status?: 'pending' | null;
    status_reason: string | null;
    status_note: string | null;
    location: string | null;
    /**
     * When the customer's `status` was last changed — see
     * App\Services\CustomerStatusService, the only writer of this column.
     * Null for a customer that has never gone through a disconnect/suspend/
     * reconnect transition since prepaid-pause-handling.md shipped. Present
     * only where CustomerController::shapeCustomer() supplies it
     * (Customers/Index.tsx, Customers/Show.tsx) — the Disconnections board
     * and eligibility list don't need it and omit it, same convention as
     * `total_arrears` below.
     */
    status_changed_at?: string | null;
    /**
     * Set (true/false) only when this customer was suspended WITH an
     * active/unexpired prepaid window at the time — the admin's pause/
     * continue choice for the CURRENT suspension cycle
     * (references/prepaid-pause-handling.md). Null otherwise, including
     * always once reconnected (cleared back to null every time). Same
     * availability caveat as `status_changed_at` above.
     */
    prepaid_paused?: boolean | null;
    /**
     * Present only on rows returned by the Disconnections page's
     * "flagged for non-payment" tab (?eligible=1) — see
     * App\Services\CustomerEligibilityService::shape(). Absent on the
     * plain status-board tab.
     */
    total_arrears?: string;
    arrears_ratio?: number;
    months_overdue?: number;
    /** The customer's branch — Payments/Create prices prepayment offers by it. */
    branch_uuid?: string | null;
    /** Old debt still unpaid (Payments/Create): a prepayment offer collects it first. */
    unpaid_debt?: string;
    /**
     * Customer archiving (customer-deletion deliberation, 2026-08-29).
     * `has_billing_history` decides "Archive customer" vs "Delete row" in
     * the list action menu — present on CustomerController::shapeCustomer()
     * rows (Customers/Index + Show). The archived_* fields are non-null
     * only for a currently-archived customer (the ?archived=1 view and the
     * archived detail page).
     */
    has_billing_history?: boolean;
    archived_at?: string | null;
    archived_by_name?: string | null;
    archived_reason?: string | null;
    /** What an archived customer left owing — on their record only, never in "owed now". */
    left_owing?: string | null;
    /**
     * This customer's ticked services/options (services.md section 6) —
     * `bill` above is the sum of these. Present only where
     * CustomerController::shapeCustomer() eager-loaded `subscriptions`
     * (Customers/Edit + Show); `undefined` elsewhere (the Index list, the
     * Disconnections board), matching the other optional fields above.
     */
    services?: CustomerServiceSummary[];
}

/** One row of `Customer.services` — a ticked base service or one of its options. */
export interface CustomerServiceSummary {
    service_uuid: string;
    service_name: string;
    service_variant_uuid: string | null;
    service_variant_name: string | null;
    price: string;
}

/** One option ("channel") a service offers — services.md section 4. */
export interface ServiceVariantOption {
    uuid: string;
    name: string;
    price: string;
    active: boolean;
}

/**
 * One entry of `service_catalogue`, the tick-list `Customers/Create.tsx` and
 * `Customers/Edit.tsx` render (CustomerController::serviceCatalogue()).
 * Every ACTIVE service, plus — when editing an existing customer — any
 * service/option they already hold even if it has since gone inactive.
 */
/** A price option of a service (Settings → Services) — a quick pick besides its default price. */
export interface ServicePriceOption {
    amount: string;
    label: string | null;
}

export interface ServiceCatalogueEntry {
    uuid: string;
    name: string;
    description: string | null;
    price: string;
    /** Quick picks besides `price` (the default); another amount only with `customers.custom_price`. */
    price_options?: ServicePriceOption[];
    /** No customer may be set below this (null: no minimum). */
    min_price?: string | null;
    is_default: boolean;
    active: boolean;
    variants: ServiceVariantOption[];
}

/** A ticked service (or one of its options) on the customer add/edit form. */
export interface CustomerServiceSelectionForm {
    service_uuid: string;
    service_variant_uuid: string | null;
    price: string;
}

export type VerificationStatus = 'pending' | 'verified' | 'rejected';
export type PaymentFrequency = 'monthly' | 'yearly' | 'months';

/** What a payment is for — Payment::PURPOSES (docs/plans/installation-and-promotions.md). Read-only. */
export type PaymentPurpose = 'subscription' | 'installation' | 'technician_fee';

/** How the customer paid — Payment::METHODS (docs/plans/cash-controls.md). */
export type PaymentMethod = 'cash' | 'mtn_momo' | 'orange_money' | 'bank';

export interface PaymentVerification {
    uuid: string;
    status: 'pending' | 'approved' | 'rejected';
    receipt_photo_url: string | null;
    momo_ref: string | null;
    momo_status: string | null;
    verified_by: string | null;
    verified_at: string | null;
    notes: string | null;
}

export type PaymentReceiptStatus = 'issued' | 'void';

/**
 * The business-issued receipt for a verified payment (Wave 2 of
 * docs/plans/payment-receipts-and-whatsapp.md). Distinct from
 * PaymentVerification.receipt_photo_url (proof-of-payment evidence).
 */
export interface PaymentReceipt {
    uuid: string;
    receipt_number: string;
    status: PaymentReceiptStatus;
    issued_at: string | null;
    amount: string;
    /** Authenticated staff PDF download route. */
    download_url: string;
    /** Signed ~7-day public link — the WhatsApp-shareable PDF. */
    shared_url: string;
    /** How many times the receipt has been sent (any channel) — sent_log length. */
    sent_count: number;
    /** ISO timestamp of the most recent send, or null if never sent. */
    last_sent_at: string | null;
    /** 'whatsapp_manual' | 'email' — how it was last sent. */
    last_sent_channel?: string | null;
    /** The customer's email the receipt would be emailed to, if any. */
    email_to?: string | null;
    /** Why "Email receipt" is unavailable (no email, email switched off, void), or null. */
    email_unavailable_reason?: string | null;
}

/** The trimmed receipt indicator carried on Payments/Index.tsx list rows. */
export interface PaymentReceiptSummary {
    uuid: string;
    receipt_number: string;
    status: PaymentReceiptStatus;
}

export interface Payment {
    uuid: string;
    customer_uuid: string;
    customer_name: string;
    customer_phone?: string | null;
    customer_bill: string;
    zone_name?: string | null;
    /**
     * The customer's current `total_arrears`, from `customer.latestManuscript`
     * — only populated on Payments/Show.tsx (App\Http\Controllers\
     * PaymentController::show() eager-loads that relation specifically for
     * this); always null on Payments/Index.tsx's list rows. Feeds the
     * "Adjust Arrears" entry point on the detail page — see
     * .claude/skills/cncms-context/references/arrears-adjustment.md's
     * 2026-08-27 addendum.
     */
    customer_total_arrears?: string | null;
    amount: string;
    credit: string;
    frequency: PaymentFrequency;
    purpose?: PaymentPurpose;
    /** "Monthly bill", "Installation", "Relocation", "Re-installation" — what the money was for. */
    purpose_label?: string;
    method: PaymentMethod;
    method_reference: string | null;
    months: number | null;
    expiration_date: string | null;
    verification_status: VerificationStatus;
    recorded_offline: boolean;
    recorded_by_device?: string | null;
    recorded_by_name?: string | null;
    /** A phone payment the server took but holds for the office — why. */
    held_reason?: string | null;
    /** Recorded since cash controls started: its collector owes a handover for it, so it is rejected, never deleted. */
    under_cash_controls?: boolean;
    created_at: string;
    // The field agent's actual offline-collection timestamp, distinct from
    // `created_at` (server-arrival time) — see App\Services\SyncService::
    // pushPayment()'s doc comment. Null for a web-recorded payment or a
    // synced payment whose client didn't send a timestamp.
    collected_at: string | null;
    processed_at: string | null;
    verification?: PaymentVerification | null;
    /** Lightweight receipt indicator (list rows). Null until issued. */
    receipt?: PaymentReceiptSummary | null;
    /** A second payment for the customer that month — checked by someone other than its recorder. */
    possible_duplicate?: boolean;
    /** Reversed after it was verified — final; the correct payment is recorded again. */
    reversed_at?: string | null;
    reversal_reason?: string | null;
    can_reverse?: boolean;
    /** May mark this customer's payments of the month "Not a duplicate" (Possible duplicates tab). */
    can_clear_duplicate?: boolean;
    /** Its cash was already handed in at a daily handover. */
    handed_in?: boolean;
    /** Taken at the desk: reversed as a mistake, it leaves the till itself. */
    at_desk?: boolean;
    duplicate_reason?: string | null;
    duplicate_note?: string | null;
    /** The earlier payment to compare it with (Show only). */
    duplicate_of?: {
        uuid: string;
        amount: string;
        collected_at: string | null;
        verification_status: string;
        receipt_number: string | null;
        recorded_by_name: string | null;
    } | null;
}

export interface Manuscript {
    customer_uuid: string;
    customer_name: string;
    customer_code: string;
    phone: string | null;
    zone_name: string | null;
    level: CustomerLevel;
    bill: string;
    total_arrears: string;
    credit: string;
    total_bill: string;
    payment_expiration: string | null;
    /** Draw-down (references/prepayment-drawdown.md): whole billing periods
     * still covered by a months/yearly prepayment, and the rate locked when
     * it was paid. 0 / null outside a prepaid window. */
    prepaid_months_remaining: number;
    /** Installation phase 2: foregone value of free services this month (FREE label). */
    free_value?: string;
    /** Bill cancellations (2026-12-06): what came off this bill. */
    cancelled_value?: string;
    /** Corrected after it was sent: send it again. */
    needs_resend?: boolean;
    prepaid_rate: string | null;
    period: string;
    status: CustomerStatus;
    /**
     * wa.me deep link pre-filled with this customer's bill reminder
     * (App\Services\BillNotificationService::waLink()), or null when they
     * have no usable phone number on file, no manuscript to remind them
     * about, or are not an active customer (bills are only sent to active
     * customers) — see Manuscripts/Index.tsx's "Send Bill" action.
     */
    wa_link: string | null;
}

export interface ManuscriptSummary {
    total_customers: number;
    total_bill: string;
    total_arrears: string;
    total_credit: string;
    total_collected: string;
    /** Active customers with something to pay this period — who gets a bill. */
    bills_to_pay: number;
    /** Reserved VIPs nobody bills — not in total_customers, shown apart. */
    vip_not_billed: number;
    collection_rate: number;
}

/**
 * One flagged row from GET /manuscripts/pre-run-review
 * (App\Services\ManuscriptPreRunReviewService::reviewList()'s `customers`
 * shape) — an active customer with nothing covering the upcoming period yet.
 * Shared by the pre-run review modal/panel (Manuscripts/Index.tsx's Calculate
 * confirm modal) and its large-count full-board companion
 * (Manuscripts/PreRunReviewList.tsx).
 */
export interface PreRunReviewCustomer {
    uuid: string;
    name: string;
    zone_uuid: string | null;
    zone_name: string | null;
    phone: string | null;
    bill: string;
    last_payment_date: string | null;
}

export interface PreRunReviewSummary {
    count: number;
    total_exposure: string;
}

/** One row of the "Not paid yet" page (/payments/unpaid). */
export interface UnpaidCustomer extends PreRunReviewCustomer {
    account_code: string;
    /** What that month's bill asked for (bill + arrears − credit); null when no bill was generated for it. */
    amount_due: string | null;
    /** Payments recorded but still waiting for verification ("pending" tab only). */
    pending_amount: string | null;
    /** Verified payments towards this month's bill ("Still owing" tab), null when none. */
    paid_amount: string | null;
    /** What is still left to pay on this month's bill. */
    owed: string;
    /** The last payment reminder about this month's bill (owner, 2026-12-07). */
    reminded: { at: string; by: string | null } | null;
    /** wa.me link with the reminder; null when it cannot be sent (no usable number, not allowed, past month). */
    reminder_url: string | null;
}

/** A row of /customers/missing-phone (MissingPhoneService) — an active customer with no usable WhatsApp number. */
export interface MissingPhoneCustomer {
    uuid: string;
    name: string;
    account_code: string;
    zone_uuid: string | null;
    zone_name: string | null;
    /** On file but not usable; null = nothing on file. */
    phone: string | null;
    location: string | null;
}

export interface MissingPhoneZoneCount {
    zone_uuid: string | null;
    zone_name: string;
    missing: number;
    total: number;
}

export interface UnpaidSummary {
    unpaid_count: number;
    unpaid_total: string;
    pending_count: number;
    pending_total: string;
    /** Paid part of the bill, the rest still owed (owner, 2026-12-07). */
    owing_count: number;
    owing_total: string;
}

/** GET /manuscripts/pre-run-review's full JSON response shape. */
export interface PreRunReviewResponse {
    period: string;
    /** Active customers the run bills (unbilled VIPs left out). */
    will_bill?: number;
    /** A run for this period still computing or waiting for review — it blocks a new one. */
    waiting_run?: WaitingManuscriptRun | null;
    summary: PreRunReviewSummary;
    customers: PreRunReviewCustomer[];
}

/** A manuscript run nobody has finished (App\Services\ManuscriptRunAlertService::waiting()). */
export interface WaitingManuscriptRun {
    uuid: string;
    period: string;
    period_label: string;
    status: 'queued' | 'pending_review';
    trigger: string;
    since: string;
}

export interface CustomerManuscriptSummary {
    uuid: string;
    bill: string;
    total_arrears: string;
    credit: string;
    total_bill: string;
    payment_expiration: string | null;
    prepaid_months_remaining: number;
    free_value?: string;
    cancelled_value?: string;
    prepaid_rate: string | null;
    period: string;
}

export interface CustomerRecentPayment {
    uuid: string;
    amount: string;
    credit: string;
    frequency: PaymentFrequency;
    purpose?: PaymentPurpose;
    verification_status: VerificationStatus;
    created_at: string;
}

export type ArrearsAdjustmentDirection = 'decrease' | 'increase';
/** Which side of `net = arrears - credit` a correction lands on. 'credit'
 * touches only the loose manuscripts.credit figure — never prepaid coverage
 * (prepaid_months_remaining / prepaid_rate), which is out of scope. */
export type ArrearsAdjustmentTarget = 'arrears' | 'credit';
export type ArrearsAdjustmentReasonCategory =
    | 'legacy_migration_error'
    | 'billing_error'
    | 'goodwill_service_outage'
    | 'bad_debt_writeoff'
    | 'credit_clawback'
    | 'other'
    | 'credit_correction'
    | 'duplicate_credit'
    | 'migration_credit_error'
    // Months a late-registered customer used before registration (LateRegistrationService).
    | 'late_registration';
export type ArrearsAdjustmentStatus = 'pending' | 'pending_second_approval' | 'approved' | 'rejected';

/**
 * A maker-checker ledger correction against one customer's arrears balance
 * for one billing period — see App\Models\ArrearsAdjustment's class doc.
 * `amount` is always positive; `direction` carries the sign.
 */
export interface ArrearsAdjustment {
    uuid: string;
    target_period: string;
    direction: ArrearsAdjustmentDirection;
    /** 'arrears' (default) or 'credit'. Absent on rows created before the
     * 2026-08-30 credit-correction addendum — treat a missing value as
     * 'arrears'. */
    target: ArrearsAdjustmentTarget;
    amount: string;
    reason_category: ArrearsAdjustmentReasonCategory;
    reason_note: string;
    status: ArrearsAdjustmentStatus;
    requested_by_name: string | null;
    approved_by_name: string | null;
    second_approved_by_name: string | null;
    rejection_reason: string | null;
    created_at: string | null;
}

/**
 * The Audit Log page's "Arrears Adjustments" sub-tab row shape —
 * App\Http\Controllers\AuditLogController::arrearsAdjustmentsTabData().
 * `can_approve`/`can_reject` are server-resolved per row (from
 * App\Policies\ArrearsAdjustmentPolicy, which is state-dependent on the
 * adjustment's current status) — the frontend never re-derives these.
 */
export interface ArrearsAdjustmentAuditRow extends ArrearsAdjustment {
    customer_uuid: string | null;
    customer_name: string | null;
    /** The customer's arrears balance for target_period at request time —
     * the "before" figure. See ArrearsAdjustmentModal's identical field. */
    arrears_snapshot: string;
    /** The credit-side counterpart of arrears_snapshot — the "before" figure
     * for a `target === 'credit'` row. Null for arrears-target rows and for
     * rows created before the 2026-08-30 addendum. */
    credit_snapshot: string | null;
    can_approve: boolean;
    can_reject: boolean;
    /** True when the signed-in user raised this request. A `super` may still
     * approve/reject it (the maker≠checker carve-out in
     * App\Policies\ArrearsAdjustmentPolicy); the review UI shows a
     * confirmation step first so the bypass is explicit. */
    is_own_request: boolean;
}

export type CustomerChargeStatus = 'open' | 'paid' | 'waived' | 'refunded';

export type CustomerChargeKind = 'installation' | 'relocation' | 'reinstallation';

/** One installation charge on the customer page (AppHttpControllersCustomerController::shapeInstallation). */
export interface CustomerCharge {
    uuid: string;
    /** installation, relocation (moved house) or reinstallation (same address). */
    kind?: CustomerChargeKind;
    kind_label?: string;
    /** Relocation: where the customer moved from and to. */
    from_zone_name?: string | null;
    to_zone_name?: string | null;
    from_location?: string | null;
    to_location?: string | null;
    note?: string | null;
    amount: string;
    paid: string;
    balance: string;
    /** What may still be recorded: balance less instalments awaiting verification. */
    recordable: string;
    status: CustomerChargeStatus;
    reason: string | null;
    requested_by_name: string | null;
    created_at: string | null;
    waiver_status: 'pending' | 'approved' | 'rejected' | null;
    waiver_reason: string | null;
    waiver_requested_by_name: string | null;
    waiver_decided_by_name: string | null;
    waiver_rejection_reason: string | null;
    waived_amount: string | null;
    /** Phase 2: the offer it came from, a fee below the offer's (D8), the refund (D9). */
    offer_name?: string | null;
    standard_amount?: string | null;
    approval_status?: 'pending' | 'approved' | 'rejected' | null;
    approval_rejection_reason?: string | null;
    refund_status?: 'pending' | 'approved' | 'rejected' | null;
    refund_amount?: string | null;
    refund_reason?: string | null;
    refund_requested_by_name?: string | null;
    refund_decided_by_name?: string | null;
    refund_rejection_reason?: string | null;
    refund_voucher_number?: string | null;
    refund_voucher_status?: string | null;
    can: {
        record_payment: boolean;
        request_waiver: boolean;
        decide_waiver: boolean;
        decide_fee?: boolean;
        request_refund?: boolean;
        decide_refund?: boolean;
    };
}

export interface CustomerInstallation {
    /** Open installation balance across all charges. */
    balance: string;
    charges: CustomerCharge[];
    can_create: boolean;
    /** False for customers from before installation fees: "not applicable", never "unpaid". */
    applicable?: boolean;
    connected_on?: string | null;
    billing_starts_period?: string | null;
    /** Registered after the connection month closed (LateRegistrationService::summary()). */
    late?: LateRegistration | null;
}

export interface LateRegistration {
    connection_month: string;
    billing_starts: string;
    months: { period: string; free: boolean; amount: string }[];
    missed_months: number;
    missed_amount: string;
    all_months: number;
    all_amount: string;
    free_months_running: boolean;
    reason: string | null;
    connected_by: string | null;
    says_paid_amount: string | null;
    says_paid_to: string | null;
    /** What a manager found became of that money; null while it is still on the cash alerts. */
    says_paid_settled: { outcome: string; note: string | null; by: string | null; at: string } | null;
    charge: {
        uuid: string;
        amount: string;
        status: string;
        cancels_free_months: boolean;
        /** Undone by an approved credit. */
        reversed: boolean;
        /** The reversal's status while one is asked for. */
        reversal_status: string | null;
        reversal_uuid: string | null;
    } | null;
    can_charge: boolean;
    /** Corrections (owner, 2026-10-28). */
    connected_on: string | null;
    /** "Y-m" — the connection date can't be later; this month undoes the late registration. */
    registered_in: string;
    can_correct: boolean;
    can_withdraw: boolean;
    can_decide: boolean;
    can_reverse: boolean;
    /** A manager (not whoever connected them) may settle what the customer says they paid. */
    can_settle_says_paid: boolean;
}

/** Relocation and re-installation fees on the customer page (CustomerController::shapeOneOffCharges). */
export interface CustomerOneOffCharges {
    /** Open relocation + re-installation balance. */
    balance: string;
    charges: CustomerCharge[];
    can_relocate: boolean;
    can_reinstall: boolean;
    can_record_payment: boolean;
    default_fees: { relocation: string | null; reinstallation: string | null };
    zones: { uuid: string; name: string; branch_name?: string | null }[];
}

export type FreeMonthGrantStatus = 'awaiting_installation_payment' | 'pending_approval' | 'approved' | 'rejected' | 'cancelled';

/** One free-month grant on the customer page (CustomerController::shapeFreeMonths). */
export interface FreeMonthGrantRow {
    uuid: string;
    group_uuid: string;
    service: string;
    months: number;
    reason: 'installation_offer' | 'compensation' | 'opening_balance';
    reason_label: string;
    note: string | null;
    status: FreeMonthGrantStatus;
    start_period: string | null;
    end_period: string | null;
    requested_by_name: string | null;
    decided_by_name: string | null;
    rejection_reason: string | null;
    cancel_reason: string | null;
    created_at: string | null;
    can: { decide: boolean; cancel: boolean };
}

export interface CustomerFreeMonths {
    grants: FreeMonthGrantRow[];
    can_request: boolean;
    max_months: number;
    /** Months the asker may still give this customer this year without approval. */
    months_without_approval_left: number;
    /** The monthly bill, for "% off" → write-off amount. */
    bill: string;
    services: { uuid: string; name: string }[];
}

/** One service's timeline — free → paid → billed (FreeMonthPlan::timelines, revision D15). */
export interface ServiceTimeline {
    service_id?: number;
    service_uuid?: string;
    service: string;
    price?: string;
    paid_amount?: string;
    free_from: string | null;
    free_until: string | null;
    paid_from: string | null;
    paid_until: string | null;
    first_billed: string | null;
    /** A late registration's closed months after the free ones — not billed unless an admin charges them. */
    not_billed_from?: string | null;
    not_billed_until?: string | null;
}

/** The coverage line — "TV Service: free Oct–Nov 2026, paid Dec 2026–Feb 2027, billed from Mar 2027" (CustomerCoverageService). */
export interface CustomerCoverage {
    services: ServiceTimeline[];
    free: { service: string; from: string; until: string }[];
    waiting: { service: string; months: number; status: FreeMonthGrantStatus }[];
    paid_until: string | null;
    first_bill: string | null;
    label: string | null;
}

/** An installation offer a manager can pick (InstallationOfferService::shape). */
export interface InstallationOfferOption {
    uuid: string;
    name: string;
    description: string | null;
    fee: string;
    is_default: boolean;
    months: { service_uuid: string; service_name: string; months: number }[];
}

/** A customer registered offline by a field agent (CustomerController::shapeFieldInstallation, phase 3). */
export interface FieldInstallationDetail {
    uuid: string;
    status: 'pending' | 'activated' | 'rejected';
    submitted_by_name: string | null;
    collected_at: string | null;
    synced_at: string | null;
    decided_by_name: string | null;
    decided_at: string | null;
    decision_note: string | null;
    corrections: Record<string, { from: unknown; to: unknown }> | null;
    possible_duplicates: { uuid: string; name: string; phone: string | null; zone: string | null; status: string }[];
    refund_voucher_number: string | null;
    refund_voucher_status: string | null;
    proposal: {
        offer_uuid: string | null;
        offer_name: string | null;
        fee: string | null;
        paid: string;
        reason: string | null;
        connected_on: string | null;
        service_plans: { service_uuid: string; service_name: string; free_from: string | null; free_months: number; paid_months: number }[];
    };
    payments: { uuid: string; amount: string; purpose: string; verification_status: string; receipt_number: string | null }[];
    can_decide: boolean;
    form: {
        zones: Zone[];
        offers: InstallationOfferOption[];
        max_free_months: number;
        /** The connection month: free months count from here, even when it has closed. */
        installation_month: string;
        /** The first month that can still be billed. */
        current_month?: string;
        today: string;
        /** Who may have connected the customer, and who did by default (the field agent). */
        staff?: { uuid: string; name: string }[];
        connected_by_uuid?: string | null;
    };
}

/** POST /customers/installation-preview (CustomerInstallationService::preview). */
export interface InstallationPreview {
    bill: string;
    fee: string;
    standard_fee: string | null;
    paid_now: string;
    installation_balance: string;
    settled_now: boolean;
    installation_month: string;
    installation_month_label: string;
    /** When they were connected — free months count from here. */
    connection_month?: string;
    connection_month_label?: string;
    /** Registered after their connection month closed. */
    late?: boolean;
    services: ServiceTimeline[];
    upfront_amount: string;
    first_bill: string | null;
    first_bill_label: string | null;
    collect_now: string;
    needs_approval: string[];
    max_free_months: number;
    line: string;
    duplicates: { uuid: string; name: string; phone: string | null; zone: string | null; status: string; openable?: boolean; other_branch?: boolean }[];
}

export type BillCancellationStatus = 'pending_approval' | 'pending_second_approval' | 'approved' | 'rejected';

/** One bill cancellation (App\Services\BillCancellationService::row()). */
export interface BillCancellationRow {
    uuid: string;
    customer: { uuid: string; name: string } | null;
    from_period: string;
    to_period: string;
    months_label: string;
    /** Whole-bill cancellations: the first month billed again. */
    billed_from: string | null;
    full: boolean;
    amount: string | null;
    total: string;
    reason: string;
    status: BillCancellationStatus;
    requested_by_name: string | null;
    approved_by_name: string | null;
    second_approved_by_name: string | null;
    rejected_by_name: string | null;
    rejection_reason: string | null;
    created_at: string | null;
    can_decide: boolean;
}

export interface CustomerBillCancellations {
    can_request: boolean;
    /** The open months, current first, with what each charges before any cancellation. */
    months: { period: string; label: string; charge: string; generated: boolean }[];
    /** Above this total a second, final approver is needed. */
    second_approval_above: string;
    cancellations: BillCancellationRow[];
}

export interface CustomerDetail extends Customer {
    description: string | null;
    created_at: string | null;
    manuscript: CustomerManuscriptSummary | null;
    recent_payments: CustomerRecentPayment[];
    arrears_adjustments: ArrearsAdjustment[];
    /** Installation fees — a separate balance, never in the bill's total or arrears. */
    installation?: CustomerInstallation;
    one_off_charges?: CustomerOneOffCharges;
    /** Free months (installation offer / compensation) and the coverage line. */
    free_months?: CustomerFreeMonths;
    coverage?: CustomerCoverage;
    /** Cancelling a bill sent by mistake — null for someone who neither asks for nor decides them. */
    bill_cancellations?: CustomerBillCancellations | null;
    /** The field registration this customer came from, if an agent registered them offline (phase 3). */
    field_installation?: FieldInstallationDetail | null;
    /** Gates the "Export full record" header control — `customers.export_record`,
     * seeded super/admin only (docs/plans/customer-record-export.md). */
    can_export_record: boolean;
}

export interface Company {
    uuid: string;
    name: string;
    location: string;
    /** Full formal head-office postal address, distinct from `location` (a short area/town tag). */
    head_office: string | null;
    email: string | null;
    phone: string;
    tech_number: string | null;
    momo_number: string | null;
    momo_name: string | null;
    reconnection_fine: string;
    /** Bills' "Pay before" day of the month (1–28); past it, customers over the arrears threshold can be disconnected. */
    payment_deadline_day: number;
    /** Two-approver threshold for the Arrears Adjustment feature (App\Services\ArrearsAdjustmentService::requiresSecondApproval()). */
    arrears_second_approval_threshold: string;
    /** Cash controls (docs/plans/cash-controls.md): a voucher above this — or one taking the day's payouts above the daily limit — needs every investor's approval. Null = no limit. */
    voucher_approval_limit: string | null;
    voucher_daily_limit: string | null;
    /** docs/plans/expenditures-and-spending-controls.md (E2): above this month's committed spend, every investor approves. Null = no cap. */
    monthly_spending_cap: string | null;
    /** Hours a collector may hold cash before the "not handed over" alert. */
    remittance_deadline_hours: number;
    /** Days a cash advance may stay unjustified before it is flagged. */
    advance_settlement_days: number;
    /** People (never the depositor) who must confirm a bank deposit before the bank is credited — 1 or 2. */
    deposit_confirmations: number;
    /** RCCM — Registre du Commerce et du Crédit Mobilier (OHADA commercial registration number). */
    rccm_number: string | null;
    /** NIU — Numéro d'Identifiant Unique (Cameroon DGI taxpayer ID). */
    niu: string | null;
    /** Media-library-backed logo URL (Company::logoDataUri()'s counterpart for the browser), null if none uploaded. */
    logo_url: string | null;
}

export interface NotificationSettings {
    uuid: string;
    whatsapp_enabled: boolean;
    email_enabled: boolean;
    sms_enabled: boolean;
    auto_send_receipts: boolean;
    /** Email every customer with an address when their money is recorded (cash controls). */
    email_collection_confirmations: boolean;
    twilio_account_sid: string | null;
    twilio_auth_token: string | null;
    twilio_whatsapp_number: string | null;
}

/** One selectable role in the Users Control Center role dropdown. */
export interface RoleOption {
    name: string;
    label: string;
    is_system: boolean;
}

/** One column in the Roles & Permissions matrix (RBAC v2 Wave 3). */
export interface RoleMatrixRow {
    uuid: string;
    name: string;
    label: string;
    description: string | null;
    is_system: boolean;
    /** The Gate::before bypass role — matrix all-on and read-only. */
    is_super: boolean;
    /** "Limited to their own zones" — a field role (2026-11-02). */
    zone_limited?: boolean;
    /** Permission strings this role currently grants (empty for is_super). */
    permissions: string[];
    /** How many tenant_users rows currently hold this role (blocks delete). */
    user_count: number;
}

/** One permission cell definition — `value` is the catalog string. */
export interface PermissionOption {
    value: string;
    label: string;
}

/** Area heading => its permissions, from App\Auth\Permission::byArea(). */
export type PermissionsByArea = Record<string, PermissionOption[]>;

/** A person's salary (branches v2 D8): the approved one, and any waiting for headquarters. */
export interface StaffSalarySummary {
    current: string | null;
    grade: string | null;
    pending: { uuid: string; amount: string } | null;
}

export interface SalaryGradeOption {
    uuid: string;
    name: string;
    min_amount: string;
    max_amount: string;
}

export interface TenantUserRow {
    id: number;
    /** Present when the viewer may set salaries. */
    salary?: StaffSalarySummary | null;
    /** A role name — a built-in (see `Role`) or a tenant custom role. */
    role: string;
    /** Purely descriptive label (e.g. "Recovery Coordinator") — separate from `role`, which drives permissions. */
    job_title: string | null;
    name: string;
    username: string;
    email: string;
    status: 'active' | 'passive';
    /** No history anywhere (and not the viewer or a platform owner) — the account may be deleted. */
    can_delete: boolean;
    /**
     * Multi-branch RBAC fence (branches-and-locations.md section 4). null
     * means unrestricted (sees every branch) — the default for everyone.
     * Only meaningful/editable once the tenant has 2+ branches; see
     * Settings/Users.tsx's conditional rendering.
     */
    branch_uuid?: string | null;
    branch_name?: string | null;
    /**
     * Narrow per-user payment-recording grant — only meaningful when
     * `role === 'worker'` (see app/Policies/PaymentPolicy.php's
     * create() doc comment). Every other role already has payments.create
     * via role, so Settings/Users.tsx only renders the toggle for worker
     * rows.
     */
    can_record_payments: boolean;
    /** Their role already records payments, so the per-person grant isn't needed. */
    role_records_payments?: boolean;
    /** Their role is limited to their own zones (a role setting). */
    zone_limited?: boolean;
    /**
     * Investor tier grant (app/Policies/ReportPolicy.php's view() doc
     * comment) — a pure additive OR with no role restriction implied
     * (unlike can_record_payments, which only makes sense on a worker
     * row). Settings/Users.tsx renders this checkbox on every row.
     */
    is_investor: boolean;
    /** An agent-role account that can't work yet: no agent profile, or no zones. Null otherwise. */
    agent_setup?: 'no_zones' | null;
}

export type CommandRunStatus = 'queued' | 'pending_review' | 'published' | 'failed' | 'rolled_back';

/**
 * Aggregate stats only (App\Services\ManuscriptGenerationBatchService::
 * aggregateComputedResult()) — never the full per-customer
 * computed_result.customers map, which SettingsCommandRunController::index()
 * deliberately excludes from the page payload (up to ~550 entries; the
 * Preview UI is a summary, matching how `metadata` is shown, not a raw
 * per-customer dump).
 */
export interface CommandRunComputedResultSummary {
    customers_processed: number;
    frozen_customers: number;
    total_arrears_sum: number;
    total_credit_sum: number;
    total_bill_sum: number;
    errors: number;
    error_details: Array<{ customer_id: number; customer_uuid: string; message: string }>;
}

/** job_batches progress (Illuminate\Bus\Batch) for a still-`queued` run. */
export interface CommandRunBatchProgress {
    total: number;
    pending: number;
    failed: number;
    finished: boolean;
}

export interface CommandRunEntry {
    uuid: string;
    command: string;
    period: string;
    ran_at: string;
    metadata: Record<string, unknown> | null;
    status: CommandRunStatus;
    computed_result_summary: CommandRunComputedResultSummary | null;
    batch_progress: CommandRunBatchProgress | null;
    published_at: string | null;
    /** ManuscriptRunLockService::isPeriodLocked() — true once this run's period has passed. A display hint only; the backend enforces the same check independently on every action. */
    is_locked: boolean;
}

/** One downloadable artifact from an async bill-generation run (App\Services\BillBatchService). */
export interface BillBatchFile {
    uuid: string;
    kind: 'zone' | 'bulk' | 'zip';
    zone_name: string | null;
    bill_count: number;
    page_count: number | null;
    size_bytes: number;
    download_url: string;
}

/** An asynchronous (queued) bill-generation run for a period (owner's 2026-08-30 ask). */
export interface BillBatch {
    uuid: string;
    status: 'queued' | 'processing' | 'completed' | 'partial' | 'failed' | 'cancelled';
    period: string;
    density: number;
    template: string;
    total_bills: number;
    total_zones: number;
    /** Which bills it printed (2026-11-28): all, not sent on WhatsApp yet, or no WhatsApp number. */
    delivery: 'all' | 'not_sent' | 'no_whatsapp';
    error_message: string | null;
    created_at: string;
    completed_at: string | null;
    files: BillBatchFile[];
}

/** Settings > Command Runs' manuscript_generation schedule config (task-scheduler.md section 4). */
export interface ManuscriptSchedule {
    enabled: boolean;
    day_of_month: number;
    last_run_at: string | null;
    next_run_at: string | null;
}

export interface ExpenseCategory {
    uuid: string;
    name: string;
    icon: string | null;
    is_active: boolean;
    sort_order: number;
}

/** docs/plans/expenditures-and-spending-controls.md: every row comes from a bon, a correction, or is legacy. */
export type ExpenditureSource = 'voucher' | 'legacy' | 'adjustment';

export interface Expenditure {
    uuid: string;
    category_name: string | null;
    amount: string;
    description: string | null;
    spent_at: string;
    notes: string | null;
    source: ExpenditureSource;
    status: 'active' | 'void';
    relates_to_period: string | null;
    recorded_offline: boolean;
    recorded_by_name: string | null;
    voucher: { uuid: string; number: string } | null;
    created_at: string;
}

/** App\Services\SpendingControlService::summary() — one month's spending picture. */
export interface SpendingSummary {
    period: string;
    spent: string;
    committed: string;
    cap: string | null;
    cap_pct: number | null;
    income: string;
    net: string;
    deficit: boolean;
    budget_total: string;
    budget_warnings: number;
    categories: {
        uuid: string;
        name: string;
        amount: string;
        budget: string | null;
        pct: number | null;
        level: 'ok' | 'amber' | 'red';
    }[];
}

export interface DashboardIncome {
    total: string;
    verified: string;
    pending_verification: string;
    rejected: string;
    payment_count: number;
    by_purpose?: ReportIncomeByPurpose;
}

export interface DashboardExpenseCategoryBreakdown {
    name: string;
    amount: string;
    count: number;
}

export interface DashboardExpenses {
    total: string;
    by_category: DashboardExpenseCategoryBreakdown[];
}

export interface DashboardPnl {
    net: string;
    margin_pct: number;
}

export interface DashboardBudgetVariance {
    category: string;
    budgeted: string;
    actual: string;
    variance: string;
    variance_pct: number;
}

export interface ResourcesDashboard {
    period: string;
    income: DashboardIncome;
    expenses: DashboardExpenses;
    pnl: DashboardPnl;
    budgets: DashboardBudgetVariance[];
}

export type ReportTier = 'daily' | 'weekly' | 'monthly';

export interface ReportDelta {
    pct: number;
    direction: 'up' | 'down' | 'flat';
}

/** Installation fees, phase 1: verified income split by what it was for. */
export interface ReportIncomeByPurpose {
    subscription: string;
    installation: string;
    relocation?: string;
    reinstallation?: string;
}

export interface ReportPaymentsBreakdown {
    total: string;
    verified: string;
    pending: string;
    rejected: string;
    count: number;
    /** Verified income by purpose — technician fees are never in report figures. */
    by_purpose?: ReportIncomeByPurpose;
}

export interface ReportPendingQueueItem {
    uuid: string;
    customer_name: string;
    amount: string;
    age_hours: number;
}

export interface ReportPendingQueue {
    count: number;
    total: string;
    oldest_age_hours: number | null;
    oldest_created_at: string | null;
    items: ReportPendingQueueItem[];
}

export interface ReportPaymentRow {
    uuid: string;
    customer_name: string;
    zone_name: string;
    amount: string;
    verification_status: VerificationStatus;
    created_at: string;
}

export interface ReportVerificationsActioned {
    approved: number;
    rejected: number;
}

export interface ReportStatusChange {
    from: string | null;
    to: string | null;
    count: number;
}

export interface ReportOfflineSyncDevice {
    device: string | null;
    count: number;
    total: string;
}

export interface ReportOfflineSync {
    count: number;
    total: string;
    by_device: ReportOfflineSyncDevice[];
}

export interface DailyReport {
    tier: 'daily';
    date: string;
    label: string;
    is_current: boolean;
    payments: ReportPaymentsBreakdown;
    payments_today: ReportPaymentRow[];
    pending_queue: ReportPendingQueue;
    verifications_actioned: ReportVerificationsActioned;
    new_customers: { count: number };
    status_changes: ReportStatusChange[];
    expenditures: { count: number; total: string };
    offline_sync: ReportOfflineSync;
}

export interface ReportLeagueRow {
    zone_uuid: string;
    zone_name: string;
    collected: string;
    expected: string;
    ratio_pct: number;
}

export interface ReportSlaRow {
    branch_name: string;
    count: number;
    total: string;
}

export interface WeeklyReport {
    tier: 'weekly';
    week_start: string;
    week_end: string;
    label: string;
    is_current: boolean;
    collections: { total: string; verified: string; count: number; by_purpose?: ReportIncomeByPurpose };
    daily_breakdown: ReportTrendPoint[];
    new_customers: number;
    net_disconnections: number;
    deltas: {
        collections_total: ReportDelta | null;
        payment_count: ReportDelta | null;
        new_customers: ReportDelta | null;
        net_disconnections: ReportDelta | null;
    };
    league_table: ReportLeagueRow[];
    verification_sla: ReportSlaRow[];
}

export interface ReportBillingLedger {
    ran_at: string | null;
    customers_processed: number | null;
    frozen_customers: number | null;
    total_bill_sum: string | null;
    total_arrears_sum: string | null;
    total_credit_sum: string | null;
    errors: number | null;
    error_details: Array<Record<string, unknown>>;
    duration_ms: number | null;
}

export interface ReportArrearsAging {
    '1x': number;
    '2x': number;
    '3x_plus': number;
}

export interface ReportCollectionHealth {
    collection_rate: number;
    total_collected: string;
    total_bill: string;
    arrears_aging: ReportArrearsAging;
}

export interface ReportTrendPoint {
    date: string;
    verified: string;
    payment_count: number;
}

export interface ReportArrearsAdjustmentsWrittenOff {
    count: number;
    total: string;
}

export interface MonthlyReport {
    tier: 'monthly';
    period: string;
    label: string;
    is_current: boolean;
    collections_cash_received: ReportPaymentsBreakdown;
    arrears_adjustments_written_off: ReportArrearsAdjustmentsWrittenOff;
    billing_ledger: ReportBillingLedger | null;
    collection_health: ReportCollectionHealth;
    trend: ReportTrendPoint[];
    pnl?: ResourcesDashboard;
    /** Installation phase 2: installations, promo cost (foregone revenue, never income) and who gave what. */
    installations?: ReportInstallations;
}

export interface ReportInstallations {
    by_offer: { offer: string; count: number; fees: string }[];
    installation_income: string;
    /** Relocation and re-installation: fees raised and verified income this period. */
    one_off_charges?: { kind: CustomerChargeKind; label: string; count: number; fees: string; income: string }[];
    promo_cost: string;
    customers_on_promo: number;
    ending_soon: { customer: string; service: string; ends: string }[];
    grants_by_user: { user: string; requested: number; approved: number; waivers_approved: number }[];
}

export type ReportData = DailyReport | WeeklyReport | MonthlyReport;

export type RegistrationStatus = 'pending' | 'approved' | 'rejected';

export interface LandlordTenant {
    id: string;
    name: string;
    slug: string;
    domain: string | null;
    is_active: boolean;
    registration_status: RegistrationStatus;
    rejection_reason: string | null;
    bulk_whatsapp_enabled: boolean;
    show_on_homepage: boolean;
    homepage_caption: string | null;
    homepage_logo_url: string | null;
    created_at: string | null;
    /** Free demo (Tenant::isOnDemo): Y-m-d dates, null when never on a demo. */
    demo_starts_on: string | null;
    demo_ends_on: string | null;
    /** 0 on the last day, negative once ended (read-only); null when not on a demo. */
    demo_days_left: number | null;
    activated_at: string | null;
}

export interface Agent {
    uuid: string;
    name: string;
    location: string;
    phone: string;
    zone_uuid: string;
    zone_name: string | null;
    salary: string;
    email: string | null;
    dob: string | null;
    marital_status: 'yes' | 'no' | null;
    children: number | null;
    status: 'active' | 'inactive';
    last_sync_at: string | null;
    /** Zones they cover and customers they look after (App\Services\ZoneCoverageService) — Agents list only. */
    zones_covered?: number;
    customers_covered?: number;
    customer_limit?: number | null;
    workload_status?: 'normal' | 'busy' | 'overloaded' | null;
    /** False for an old agent record from before agents were users — offered "Create login". */
    has_login?: boolean;
}

export type ComplaintCategory = 'operational' | 'customer';
export type ComplaintStatus = 'open' | 'in_progress' | 'resolved';

/**
 * Mirrors App\Http\Controllers\ComplaintController::formatComplaint() /
 * Api\ComplaintController's ComplaintResource. `escalated_at` is always
 * null today — nothing writes it yet (the escalation engine,
 * references/task-scheduler.md section 5, is a separate later build) — but
 * the field is here now so that work is a data-wiring change, not a
 * frontend rewrite. See resources/tsx/lib/complaintState.ts for how the
 * 5-state Badge treatment (references/complaint-desk.md section 6) is
 * derived from `status` + `created_at` + `escalated_at`.
 */
export interface Complaint {
    uuid: string;
    category: ComplaintCategory;
    title: string;
    description: string;
    urgent: boolean;
    status: ComplaintStatus;
    customer_uuid: string | null;
    customer_name: string | null;
    zone_name: string | null;
    submitted_by_name: string | null;
    assigned_to_name: string | null;
    resolved_by_name: string | null;
    resolved_at: string | null;
    resolution_notes: string | null;
    escalated_at: string | null;
    duplicate_of_uuid: string | null;
    duplicate_of_title?: string | null;
    created_at: string;
}

export interface ComplaintDuplicateCandidate {
    uuid: string;
    title: string;
    status: ComplaintStatus;
    submitted_by_name: string | null;
    created_at: string;
}

export interface ComplaintDashboardStats {
    open: number;
    approaching_deadline: number;
    escalated: number;
    resolved_this_week: number;
}

export type AuditAction = 'create' | 'update' | 'delete';

export interface AuditLogUser {
    uuid: string;
    name: string;
}

export interface AuditLogEntry {
    id: number;
    table_name: string;
    record_uuid: string;
    action: AuditAction;
    old_values: Record<string, unknown> | null;
    new_values: Record<string, unknown> | null;
    user: AuditLogUser | null;
    /** Landlord who made this change while impersonating `user`. */
    impersonated_by: string | null;
    ip_address: string | null;
    device_id: string | null;
    created_at: string;
    summary: string;
}

export interface AuditLogFilters {
    table_name?: string | null;
    action?: AuditAction | null;
    user_uuid?: string | null;
    search?: string | null;
    record_uuid?: string | null;
    from?: string | null;
    to?: string | null;
}
