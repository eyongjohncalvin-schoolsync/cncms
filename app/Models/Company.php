<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasUuid;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

#[Fillable(['branch_id', 'name', 'location', 'head_office', 'email', 'phone', 'tech_number', 'momo_number', 'momo_name', 'reconnection_fine', 'arrears_second_approval_threshold', 'voucher_approval_limit', 'voucher_daily_limit', 'monthly_spending_cap', 'remittance_deadline_hours', 'advance_settlement_days', 'rccm_number', 'niu', 'default_locale', 'bill_template', 'bills_per_page', 'max_free_months', 'relocation_fee', 'reinstallation_fee', 'agent_customer_limit', 'compensation_months_without_approval', 'deposit_confirmations', 'bill_note_receipt', 'bill_note_momo', 'bill_note_custom', 'bill_color_primary', 'bill_color_accent', 'bill_watermark', 'payment_deadline_day'])]
#[RouteKey('uuid')]
class Company extends Model implements HasMedia
{
    use Auditable, HasUuid, InteractsWithMedia;

    /**
     * The three bill card layouts — see resources/views/pdf/bills/
     * classic.blade.php / compact.blade.php / modern.blade.php and this
     * cycle's design review (Settings/BillPrinting.tsx). This codebase has
     * no app/Enums/ directory and doesn't use backed enums — a plain const
     * array + Rule::in() validation (see UpdateBillPrintingRequest) is the
     * established convention here, not the first backed enum.
     */
    public const array BILL_TEMPLATES = ['classic', 'compact', 'modern'];

    /**
     * Valid N-up densities for the bulk bill grid (resources/views/pdf/
     * bills/_grid.blade.php) — 1 bill per sheet, or 2/3/4 tiled onto one
     * sheet using the 'compact' template (2 and 3 stack in a single
     * column, 4 is a 2x2 grid).
     */
    public const array BILLS_PER_PAGE_OPTIONS = [1, 2, 3, 4];

    /** The logo faded behind each bill (App\Support\BillBranding). */
    public const array BILL_WATERMARKS = ['off', 'very_light', 'light'];

    /** Longest custom bill message that still fits the 3-per-A4 card. */
    public const int BILL_NOTE_MAX = 90;

    /** Bills are due on this day of the month until the company sets its own. */
    public const int DEFAULT_PAYMENT_DEADLINE_DAY = 5;

    /** The company's "pay before" day (1–28), headquarters' setting for every branch. */
    public static function paymentDeadlineDay(): int
    {
        return (int) (self::cached()?->payment_deadline_day ?? self::DEFAULT_PAYMENT_DEADLINE_DAY);
    }

    /**
     * The "pay before" date printed for a billing period, e.g. "05 December 2026".
     *
     * @param  string  $period  'Y-m'
     */
    public static function paymentDeadlineLabel(string $period): string
    {
        return Carbon::createFromFormat('!Y-m', $period)
            ->day(self::paymentDeadlineDay())
            ->format('d F Y');
    }

    protected function casts(): array
    {
        return [
            'reconnection_fine' => 'decimal:2',
            'arrears_second_approval_threshold' => 'decimal:2',
            'voucher_approval_limit' => 'decimal:2',
            'voucher_daily_limit' => 'decimal:2',
            'monthly_spending_cap' => 'decimal:2',
            'remittance_deadline_hours' => 'integer',
            'advance_settlement_days' => 'integer',
            'payment_deadline_day' => 'integer',
            'cash_controls_start_date' => 'date',
            'bills_per_page' => 'integer',
            'bill_note_receipt' => 'boolean',
            'bill_note_momo' => 'boolean',
            'agent_customer_limit' => 'integer',
            // Default relocation / re-installation fees; null = no default.
            'relocation_fee' => 'decimal:2',
            'reinstallation_fee' => 'decimal:2',
        ];
    }

    /**
     * Nullable — see 2026_08_24_160020_add_branch_id_to_companies_table.php
     * and branches-and-locations.md section 3. `companies` becoming
     * branch-scoped is forward-looking (each branch could get its own
     * Company row later); today every tenant still has exactly one Company
     * row, backfilled to "Main Branch".
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Single-file 'logo' collection — see
     * .ai/skills/cncms/cncms-context/references/company-settings.md.
     * singleFile() means each new upload (via
     * SettingsCompanyController::update()'s addMediaFromRequest()->
     * toMediaCollection('logo')) automatically replaces/deletes the
     * previous logo, so there's never more than one media row for this
     * collection per Company.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('logo')
            ->singleFile()
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml']);
    }

    /**
     * Where the browser / the mobile app can load this tenant's logo, or null
     * when none is uploaded. Never getFirstMediaUrl(): the `public` disk is
     * tenant-suffixed (storage/tenant{id}/app/public), but its /storage URL
     * goes through public/storage, which only reaches the CENTRAL
     * storage/app/public — so that URL 404s for every tenant. The logo is
     * streamed by CompanyLogoController instead; `v` (the media id) busts
     * browser caches when a new logo replaces the old one.
     */
    public function logoUrl(bool $forApi = false): ?string
    {
        $media = $this->getFirstMedia('logo');

        if (! $media instanceof Media) {
            return null;
        }

        return url(($forApi ? '/api/v1/company/logo' : '/company/logo').'?v='.$media->id);
    }

    /**
     * Base64 `data:` URI for the current logo, or null if none is set.
     * dompdf (used for bill/manuscript PDFs) can't reliably fetch a
     * storage: URL mid-render (no guaranteed network/auth context), so
     * PDF views embed the logo this way instead of via getFirstMediaUrl().
     * See resources/views/pdf/bill.blade.php / pdf/manuscript.blade.php.
     */
    public function logoDataUri(): ?string
    {
        $media = $this->getFirstMedia('logo');

        if (! $media instanceof Media || ! is_file($media->getPath())) {
            return null;
        }

        $contents = file_get_contents($media->getPath());

        if ($contents === false) {
            return null;
        }

        return 'data:'.$media->mime_type.';base64,'.base64_encode($contents);
    }

    /**
     * Cache key PREFIX for the cached() singleton lookup below. Stancl
     * Tenancy's CacheTenancyBootstrapper auto-prefixes this per-tenant once
     * tenancy() has been initialized, so this plain string key is safe to
     * share across tenants — do not add a tenant id to it manually.
     *
     * Branch-suffixed via cacheKey() below rather than used bare: `companies`
     * is nullable-branch_id and forward-looking toward one Company row per
     * branch (see the branch() relation's doc comment above) — today every
     * tenant still has exactly one row, so a flat key was harmless, but the
     * moment a second branch-scoped Company row exists, a flat key would
     * serve one branch's template/logo/MOMO number on another branch's
     * printed bill. Same "branch fence baked into the cache key" pattern as
     * App\Services\CustomerService::list()/findOrFail() and
     * App\Services\ManuscriptService's cache keys.
     */
    public const string CACHE_KEY = 'company:current';

    /**
     * Cache key for cached() below. One key per tenant: there is a single
     * companies row whoever reads it (branch details are layered on top by
     * forBranch(), never cached under a viewer's fence).
     */
    public static function cacheKey(): string
    {
        return self::CACHE_KEY.':all';
    }

    /**
     * Win 2 (perf): request-level memo in front of the 1-hour
     * Cache::remember() in cached() below. cached() is called at least 3x
     * per request (ResolveLocale, HandleInertiaRequests,
     * ArrearsAdjustmentService::requiresSecondApproval, plus
     * SettingsCompany/BillPrinting controllers, CustomerResource and the
     * bill views), and every one of those is otherwise a round-trip to the
     * cache store — a Redis GET, each behind its own TLS handshake on
     * Laravel Cloud. The row can't change within a single request without
     * going through forgetCache(), which drops this memo too.
     *
     * Keyed by "<tenant>:<branch fence>" rather than a bare static so a
     * long-lived process that hops tenants (queue worker, test suite) can
     * never serve one tenant's Company row to another; also flushed on
     * every tenancy initialized/ended transition (AppServiceProvider::boot())
     * as a second guard for that same case.
     *
     * @var array<string, self|null>
     */
    private static array $memo = [];

    /**
     * Cached read of the single Company settings row. Company is a
     * single-row settings table (see TenantDatabaseSeeder::seedCompany)
     * that's read on nearly every settings page load and on every
     * bill/manuscript PDF export, so it's cached for an hour and
     * invalidated explicitly via forgetCache() below — fronted by the
     * per-request memo described on self::$memo.
     */
    public static function cached(): ?self
    {
        $memoKey = (string) (tenant()?->getTenantKey() ?? 'central');

        if (array_key_exists($memoKey, self::$memo)) {
            return self::$memo[$memoKey];
        }

        return self::$memo[$memoKey] = Cache::remember(self::cacheKey(), now()->addHour(), fn () => static::query()->first());
    }

    /**
     * The company as seen by one branch (branches v2 §4.6, D4): headquarters'
     * settings with that branch's own contact details, MoMo number and fees
     * laid over them (App\Models\Branch::OVERRIDABLE; a null on the branch
     * inherits). Bills, receipts and messages use the branch of the customer
     * or payment they are about. A null branch, or a branch overriding
     * nothing, is headquarters' record itself.
     *
     * The result is a read-only view: saving it is refused.
     */
    public static function forBranch(?int $branchId): ?self
    {
        $company = self::cached();
        $branch = $branchId !== null ? Branch::allMemoized()->get($branchId) : null;

        if ($company === null || $branch === null || $branch->overrides() === []) {
            return $company;
        }

        $memoKey = (tenant()?->getTenantKey() ?? 'central').':branch:'.$branchId;

        return self::$memo[$memoKey] ??= tap(clone $company, function (self $view) use ($branch): void {
            $view->forceFill($branch->overrides());
            $view->branchView = true;
        });
    }

    /** Set on forBranch()'s read-only copies. */
    private bool $branchView = false;

    protected static function booted(): void
    {
        static::saving(function (self $company): void {
            if ($company->branchView) {
                throw new LogicException('A branch view of the company settings is read-only — save the companies row or the branch.');
            }
        });
    }

    /**
     * Drops only the per-request memo built by cached() — never the shared
     * cache entry. For the tenancy initialized/ended listeners wired in
     * AppServiceProvider::boot(), which must not fire a Cache::forget() on
     * every tenant transition.
     */
    public static function flushMemo(): void
    {
        self::$memo = [];
    }

    /**
     * Forgets both this actor's branch-fenced cache entry AND the
     * unrestricted ('all') entry — mirroring App\Services\CustomerService::
     * forgetShowCache()'s two-key forget, since a writer (always super/admin
     * per CompanyPolicy::update(), who may or may not be branch-fenced) and
     * a reader can resolve to different branch fences. Any other
     * branch-fenced caller's cached copy is left to expire via cached()'s
     * 1-hour TTL, the same staleness tradeoff CustomerService already
     * accepts.
     */
    public static function forgetCache(): void
    {
        self::flushMemo();
        Cache::forget(self::cacheKey());
        Cache::forget(self::CACHE_KEY.':all');
    }
}
