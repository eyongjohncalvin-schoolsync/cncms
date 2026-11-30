import { Head, router, useForm, usePage, usePoll } from '@inertiajs/react';
import { MenuItem } from '@headlessui/react';
import { useEffect, useMemo, useState } from 'react';
import {
    IconAlertTriangle,
    IconBrandWhatsapp,
    IconCalculator,
    IconCash,
    IconChevronDown,
    IconDownload,
    IconFileTypePdf,
    IconFileTypeXls,
    IconReceipt2,
    IconScale,
    IconSearch,
    IconUsers,
    IconFileTypeZip,
    IconFileInvoice,
    IconLayoutGrid,
    IconClock,
    IconCircleCheck,
    IconTrash,
    IconFileDots,
} from '@tabler/icons-react';
import { AppLayout } from '@/layouts/AppLayout';
import { Card, CardBody, CardHeader } from '@/components/ui/Card';
import { Badge } from '@/components/ui/Badge';
import { Table, TableHead, TableBody, Th, Td } from '@/components/ui/Table';
import { Pagination } from '@/components/ui/Pagination';
import { StatCard } from '@/components/ui/StatCard';
import { Button } from '@/components/ui/Button';
import { SelectInput } from '@/components/ui/SelectInput';
import { TextInput } from '@/components/ui/TextInput';
import { Modal } from '@/components/ui/Modal';
import { EmptyState } from '@/components/ui/EmptyState';
import { LoadingSpinner } from '@/components/ui/LoadingSpinner';
import { StatusBadge } from '@/components/shared/StatusBadge';
import { Dropdown, DropdownItem, DropdownDivider } from '@/components/ui/Dropdown';
import { ArrearsAdjustmentModal } from '@/components/customers/ArrearsAdjustmentModal';
import { PreRunReviewPanel } from '@/components/manuscripts/PreRunReviewPanel';
import { BlankBillsModal } from '@/components/manuscripts/BlankBillsModal';
import { WaitingRunsBanner } from '@/components/manuscripts/WaitingRunsBanner';
import { usePreRunReview } from '@/hooks/usePreRunReview';
import { formatCurrency } from '@/lib/formatCurrency';
import { hasPermission } from '@/lib/permissions';
import { prepaidCoverageLabel } from '@/lib/prepaidCoverageLabel';
import type { BillBatch, Manuscript, ManuscriptSummary, PageProps, PaginatedResponse, WaitingManuscriptRun, Zone } from '@/types';

interface ManuscriptFilters {
    period?: string;
    zone_uuid?: string;
    status?: string;
    search?: string;
}

interface ManuscriptsIndexProps {
    period: string;
    filters: ManuscriptFilters;
    manuscripts: PaginatedResponse<Manuscript>;
    summary: ManuscriptSummary;
    zones: Zone[];
    billBatches: BillBatch[];
    /** Zones with no active responsible collector — warned about before generating bills. */
    uncoveredZones?: number;
    /** How many bills each "Which bills" choice would print — loaded when the dialog opens. */
    billDelivery?: BillDeliverySplit;
    /** Runs still computing or waiting for review (owner, 2026-11-30). */
    waitingRuns?: WaitingManuscriptRun[];
}

type BillDeliveryOption = 'all' | 'not_sent' | 'no_whatsapp';

interface BillDeliverySplit {
    all: number;
    not_sent: number;
    no_whatsapp: number;
    sent: number;
}

const DELIVERY_CHOICES: { value: BillDeliveryOption; label: string; hint: string }[] = [
    {
        value: 'not_sent',
        label: 'Not sent on WhatsApp yet',
        hint: 'Send bills from "To send" first (press Skip on any number that doesn’t work), then print what’s left.',
    },
    {
        value: 'no_whatsapp',
        label: 'No WhatsApp number only',
        hint: 'Customers with no usable phone number on file.',
    },
    { value: 'all', label: 'All bills', hint: 'Every customer with something to pay.' },
];

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/**
 * 2026-08-28 correction (business-rules.md section 2): a manuscript run
 * triggered near month-end governs the UPCOMING month, not the one it's
 * clicked in — matches the identical default now computed server-side in
 * ManuscriptController::calculate()/preRunReview()/preRunReviewFull().
 * Computed independently of the page's own (possibly filtered-to-a-past-
 * period) `period` prop — Run Calculation must always default to the real
 * upcoming period regardless of which period the admin happens to be
 * browsing.
 */
function upcomingPeriod(): string {
    const now = new Date();
    const next = new Date(now.getFullYear(), now.getMonth() + 1, 1);

    return `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}`;
}

export default function ManuscriptsIndex({
    period,
    filters,
    manuscripts,
    summary,
    zones,
    billBatches,
    uncoveredZones = 0,
    billDelivery,
    waitingRuns = [],
}: ManuscriptsIndexProps) {
    const { auth } = usePage<PageProps>().props;
    // RBAC v2 Wave 4: display affordances from the shared permission matrix
    // (auth.user.permissions), each mirroring the matching ManuscriptPolicy
    // method after Wave 2's enforcement swap.
    const canExport = hasPermission(auth.user?.permissions, 'manuscripts.export');
    const canCalculate = hasPermission(auth.user?.permissions, 'manuscripts.calculate');
    const canSendBill = hasPermission(auth.user?.permissions, 'manuscripts.send_bill');
    const canRequestArrears = hasPermission(auth.user?.permissions, 'arrears.request');

    const [confirmOpen, setConfirmOpen] = useState(false);
    const [isFiltering, setIsFiltering] = useState(false);
    const [search, setSearch] = useState(filters.search ?? '');
    // Adjust-Arrears modal target. Held at page level, NOT inside the row
    // <Dropdown> — a Headless UI menu unmounts its contents the instant an
    // item is clicked, which would tear the modal down mid-open ("flashes
    // and disappears, backdrop stuck").
    const [adjustCustomer, setAdjustCustomer] = useState<{
        uuid: string;
        name: string;
        manuscript: { total_arrears: string; credit: string };
    } | null>(null);

    const calculateForm = useForm({ period: upcomingPeriod(), confirmed_rerun: false });

    // Fetched on-demand, only while the confirm modal is actually open — not
    // on page load or on every filter change (the design ask) — keyed on
    // calculateForm.data.period (the value that will actually be submitted)
    // rather than the page's own `period` prop, so the review list can never
    // silently disagree with what Calculate is about to run.
    const preRunReview = usePreRunReview(calculateForm.data.period, undefined, confirmOpen);

    // Advisory, not a hard per-row gate (a legitimately long list — e.g.
    // early in the month — must stay usable): the submit button only waits
    // for the review list's FIRST load attempt to settle (data or an error,
    // either counts as "the admin has now seen it") before becoming
    // reachable, never for every flagged name to be individually dismissed.
    const reviewSettled = preRunReview.data !== null || preRunReview.error !== null;

    // dispatch() throws a validation error on the `period` field for TWO
    // distinct reasons that must not be conflated (final-verification-pass
    // fix): ManuscriptRerunGuard (a PUBLISHED period — confirmed_rerun:true
    // genuinely unblocks a resubmit) vs idx_command_runs_period_inflight's
    // unique-violation catch in ManuscriptGenerationBatchService::dispatch()
    // (a run for this period is still queued/pending_review — checking a
    // confirmation box and resubmitting hits this exact same error again,
    // since confirmed_rerun only bypasses the rerun guard, not the in-flight
    // lock). Distinguished by matching the rerun guard's own fixed closing
    // sentence (ManuscriptRerunGuard::describe()) rather than guessing from
    // field presence alone, so the checkbox is only ever offered when it can
    // actually help.
    const periodError = calculateForm.errors.period;
    const rerunBlocked = !!periodError && periodError.includes('Confirm the rerun if you really intend to recompute this period.');
    const inFlightBlocked = !!periodError && !rerunBlocked;

    function openConfirm() {
        calculateForm.clearErrors();
        calculateForm.setData('confirmed_rerun', false);
        setConfirmOpen(true);
    }

    function closeConfirm() {
        setConfirmOpen(false);
        calculateForm.clearErrors();
        calculateForm.setData('confirmed_rerun', false);
    }

    function applyFilter(next: Partial<ManuscriptFilters>) {
        router.get(
            '/manuscripts',
            { ...filters, period, ...next },
            {
                preserveState: true,
                replace: true,
                onStart: () => setIsFiltering(true),
                onFinish: () => setIsFiltering(false),
            },
        );
    }

    function submitSearch() {
        applyFilter({ search: search.trim() || undefined });
    }

    function submitCalculate() {
        calculateForm.post('/manuscripts/calculate', {
            onSuccess: () => setConfirmOpen(false),
        });
    }

    // Fire-and-forget: logs a `messages` row (channel: 'whatsapp', status:
    // 'link_opened') alongside the wa.me link the browser opens itself via
    // the anchor's own href/target="_blank" — see
    // ManuscriptController::sendBill()'s doc comment for why no backend
    // round-trip is needed to actually send. preserveScroll/preserveState
    // keep this from disrupting the list the staff member is working
    // through (bill-notifications.md section 5's "queue" UX note).
    function recordBillSent(customerUuid: string) {
        router.post(
            `/manuscripts/${customerUuid}/send-bill`,
            {},
            { preserveScroll: true, preserveState: true },
        );
    }

    // Async bill generation (owner's 2026-08-30 ask). The heavy PDF render
    // moved off the web request into a Bus::batch (App\Services\BillBatchService);
    // this page kicks a run off and polls it to completion — the same
    // lightweight router.reload({ only: [...] }) primitive RunReview.tsx uses
    // for the compute batch. Only polls while a run is still working.
    const billBatchesWorking = billBatches.some((b) => b.status === 'queued' || b.status === 'processing');
    const { start: startBillPoll, stop: stopBillPoll } = usePoll(4000, { only: ['billBatches'] }, { autoStart: false });

    useEffect(() => {
        if (billBatchesWorking) {
            startBillPoll();
        } else {
            stopBillPoll();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [billBatchesWorking]);

    const [generatingBills, setGeneratingBills] = useState(false);
    // Which bills to print (owner, 2026-11-28): send on WhatsApp first, print the rest.
    const [deliveryOpen, setDeliveryOpen] = useState(false);
    const [delivery, setDelivery] = useState<BillDeliveryOption>('not_sent');
    // Blank bills for customers not yet in the system (owner, 2026-11-30).
    const [blankBillsOpen, setBlankBillsOpen] = useState(false);

    function openGenerateBills() {
        setDeliveryOpen(true);
        router.reload({ only: ['billDelivery'] });
    }

    function generateBills() {
        // A warning, never a block: management may print anyway.
        if (
            uncoveredZones > 0 &&
            !confirm(
                `${uncoveredZones} zone${uncoveredZones === 1 ? ' has' : 's have'} no active collector, so their bills will print no collector name. Generate the bills anyway?`,
            )
        ) {
            return;
        }

        router.post(
            '/manuscripts/bills/generate',
            {
                period,
                zone_uuid: filters.zone_uuid,
                status: filters.status,
                search: filters.search,
                delivery,
            },
            {
                preserveScroll: true,
                onStart: () => setGeneratingBills(true),
                onFinish: () => {
                    setGeneratingBills(false);
                    setDeliveryOpen(false);
                },
            },
        );
    }

    // Cancel an in-flight run (owner made an error and wants to start over);
    // clear a finished/cancelled run's artifacts so a fresh Generate starts
    // from nothing.
    function cancelBillBatch(uuid: string) {
        router.post(`/manuscripts/bills/batches/${uuid}/cancel`, {}, { preserveScroll: true });
    }

    function clearBillBatch(uuid: string) {
        if (!window.confirm('Delete this run and its generated PDFs? This cannot be undone.')) {
            return;
        }
        router.delete(`/manuscripts/bills/batches/${uuid}`, { preserveScroll: true });
    }

    // Recomputed only when the period/filters actually change, not on every
    // unrelated re-render (e.g. opening the calculate-confirmation modal).
    const exportParams = useMemo(() => {
        const params = new URLSearchParams();
        params.set('period', period);
        if (filters.zone_uuid) params.set('zone_uuid', filters.zone_uuid);
        if (filters.status) params.set('status', filters.status);
        if (filters.search) params.set('search', filters.search);
        return params;
    }, [period, filters.zone_uuid, filters.status, filters.search]);

    // Consolidated down to 3 compact cards (was 6, one of them an
    // oversized "hero" card) — the owner's explicit call was fewer/smaller
    // stat cards, not a rearrangement at the same size. Billed+arrears and
    // collected+rate are each folded into a single card via StatCard's
    // `hint` slot rather than getting their own card, since they're two
    // views of the same figure (arrears is part of what's billed;
    // collection_rate is collected÷billed) rather than independent facts.
    const stats = useMemo(
        () => ({
            totalCustomers: summary.total_customers.toLocaleString(),
            billsToPay: (summary.bills_to_pay ?? 0).toLocaleString(),
            // Reserved VIPs nobody bills are not counted above (owner, 2026-11-29).
            vipHint: summary.vip_not_billed ? `+${summary.vip_not_billed.toLocaleString()} VIP not billed` : undefined,
            totalBilled: formatCurrency(summary.total_bill),
            arrearsHint: `Arrears: ${formatCurrency(summary.total_arrears)}`,
            totalCollected: formatCurrency(summary.total_collected),
            collectionRateHint: `Collection rate: ${summary.collection_rate}%`,
        }),
        [summary],
    );

    // Row-level formatted currency values, recomputed only when the
    // manuscripts page itself changes — mirrors the `rows` pattern already
    // used on Customers/Index.tsx, Zones/Index.tsx, Payments/Index.tsx and
    // Agents/Index.tsx.
    const rows = useMemo(
        () =>
            manuscripts.data.map((manuscript) => ({
                manuscript,
                formattedBill: formatCurrency(manuscript.bill),
                formattedArrears: formatCurrency(manuscript.total_arrears),
                formattedCredit: formatCurrency(manuscript.credit),
                formattedTotalBill: formatCurrency(manuscript.total_bill),
                // Mapped into the `{uuid, name, manuscript: {total_arrears, credit}}`
                // shape ArrearsAdjustmentModal expects (same shape
                // Customers/Show.tsx already passes it) — trivial reshaping
                // of fields this row already carries, not a new fetch.
                arrearsCustomer: {
                    uuid: manuscript.customer_uuid,
                    name: manuscript.customer_name,
                    manuscript: { total_arrears: manuscript.total_arrears, credit: manuscript.credit },
                },
            })),
        [manuscripts.data],
    );

    return (
        <AppLayout title="Manuscripts">
            <Head title="Manuscripts" />

            {waitingRuns.length > 0 && (
                <div className="mb-6">
                    <WaitingRunsBanner runs={waitingRuns} />
                </div>
            )}

            <div className="animate-fade-up mb-6 flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h1 className="font-display text-2xl font-bold tracking-tight text-slate-900">Manuscripts — Current Period</h1>
                    <p className="mt-1 text-sm text-slate-500">Billing snapshot, arrears and collection status for every customer.</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {canExport && (
                        <Dropdown
                            align="end"
                            trigger={
                                <span className="inline-flex items-center justify-center gap-1.5 rounded-lg bg-white px-3.5 py-2.5 text-sm font-semibold text-slate-700 shadow-sm ring-1 ring-inset ring-slate-300 hover:bg-slate-50">
                                    <IconDownload size={18} stroke={1.75} />
                                    Export
                                    <IconChevronDown size={16} stroke={1.75} />
                                </span>
                            }
                        >
                            {/* Plain <a download> anchors, not Inertia <Link>s / DropdownItem's
                                href branch — these are file downloads the browser must handle
                                itself, not client-side visits. */}
                            {/* Portrait is the default register layout (fits more
                                customer rows per page); landscape is the wider
                                alternative — both map to ?orientation on the same
                                export route. */}
                            <MenuItem>
                                <a
                                    href={`/manuscripts/export?${exportParams.toString()}&orientation=portrait`}
                                    download
                                    className="flex w-full items-center gap-2 rounded-md px-3 py-2 text-left text-sm font-medium text-slate-700 transition-colors data-focus:bg-slate-100"
                                >
                                    <IconFileTypePdf size={16} stroke={1.75} />
                                    Download PDF (Portrait)
                                </a>
                            </MenuItem>
                            <MenuItem>
                                <a
                                    href={`/manuscripts/export?${exportParams.toString()}&orientation=landscape`}
                                    download
                                    className="flex w-full items-center gap-2 rounded-md px-3 py-2 text-left text-sm font-medium text-slate-700 transition-colors data-focus:bg-slate-100"
                                >
                                    <IconFileTypePdf size={16} stroke={1.75} />
                                    Download PDF (Landscape)
                                </a>
                            </MenuItem>
                            <MenuItem>
                                <a
                                    href={`/manuscripts/export?${exportParams.toString()}&format=xlsx`}
                                    download
                                    className="flex w-full items-center gap-2 rounded-md px-3 py-2 text-left text-sm font-medium text-slate-700 transition-colors data-focus:bg-slate-100"
                                >
                                    <IconFileTypeXls size={16} stroke={1.75} />
                                    Download Excel
                                </a>
                            </MenuItem>

                            <div className="my-1 h-px bg-slate-200" />

                            {/* The actual customer bill slips (not the register). The
                                render moved off the web request into a background
                                Bus::batch — this kicks a run off; the artifacts show
                                up in the "Generated Bills" panel below once ready.
                                Honours the same period/zone/status/search filters. */}
                            <MenuItem>
                                <button
                                    type="button"
                                    onClick={openGenerateBills}
                                    disabled={generatingBills}
                                    className="flex w-full items-center gap-2 rounded-md px-3 py-2 text-left text-sm font-medium text-slate-700 transition-colors data-focus:bg-slate-100 disabled:opacity-50"
                                >
                                    <IconReceipt2 size={16} stroke={1.75} />
                                    Generate Bills…
                                </button>
                            </MenuItem>
                            <MenuItem>
                                <button
                                    type="button"
                                    onClick={() => setBlankBillsOpen(true)}
                                    className="flex w-full items-center gap-2 rounded-md px-3 py-2 text-left text-sm font-medium text-slate-700 transition-colors data-focus:bg-slate-100"
                                >
                                    <IconFileDots size={16} stroke={1.75} />
                                    Blank Bills…
                                </button>
                            </MenuItem>
                        </Dropdown>
                    )}
                    {canCalculate && (
                        <Button onClick={openConfirm} className="rounded-lg px-3.5 py-2.5 text-sm font-semibold shadow-sm shadow-blue-600/20">
                            <IconCalculator size={18} stroke={1.75} />
                            Run Manuscript Calculation
                        </Button>
                    )}
                </div>
            </div>

            {/* Period dropped as its own card — the filter bar just below already
                has a live period picker, so a static "Period" tile only repeated
                it. Total Billed and Total Collected each absorb their related
                figure (arrears, collection rate) via StatCard's `hint` line
                instead of a separate card, per the owner's call to shrink this
                row rather than just re-lay it out. */}
            <div className="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div className="animate-fade-up" style={{ animationDelay: '0.05s' }}>
                    <StatCard
                        label="Total Customers"
                        value={stats.totalCustomers}
                        hint={stats.vipHint}
                        icon={<IconUsers size={20} stroke={1.75} />}
                        tone="blue"
                    />
                </div>
                {/* Owner, 2026-11-29: who actually gets a bill this period. */}
                <div className="animate-fade-up" style={{ animationDelay: '0.075s' }}>
                    <StatCard
                        label="Bills to Pay"
                        value={stats.billsToPay}
                        hint="Active customers with something to pay"
                        icon={<IconFileInvoice size={20} stroke={1.75} />}
                        tone="yellow"
                    />
                </div>
                <div className="animate-fade-up" style={{ animationDelay: '0.1s' }}>
                    <StatCard
                        label="Total Billed"
                        value={stats.totalBilled}
                        hint={stats.arrearsHint}
                        icon={<IconReceipt2 size={20} stroke={1.75} />}
                        tone="purple"
                    />
                </div>
                <div className="animate-fade-up" style={{ animationDelay: '0.15s' }}>
                    <StatCard
                        label="Total Collected"
                        value={stats.totalCollected}
                        hint={stats.collectionRateHint}
                        icon={<IconCash size={20} stroke={1.75} />}
                        tone="green"
                    />
                </div>
            </div>

            <div className="animate-fade-up mb-4 rounded-lg border border-slate-200 bg-slate-50 p-4" style={{ animationDelay: '0.25s' }}>
                <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
                    <TextInput
                        id="period"
                        label="Period"
                        type="month"
                        value={period}
                        onChange={(e) => applyFilter({ period: e.target.value })}
                        className="rounded-lg bg-white"
                    />
                    <SelectInput
                        id="zone"
                        label="Zone"
                        value={filters.zone_uuid ?? ''}
                        onChange={(e) => applyFilter({ zone_uuid: e.target.value || undefined })}
                        className="rounded-lg bg-white"
                    >
                        <option value="">All zones</option>
                        {zones.map((zone) => (
                            <option key={zone.uuid} value={zone.uuid}>
                                {zone.name}
                            </option>
                        ))}
                    </SelectInput>
                    <SelectInput
                        id="status"
                        label="Status"
                        value={filters.status ?? ''}
                        onChange={(e) => applyFilter({ status: e.target.value || undefined })}
                        className="rounded-lg bg-white"
                    >
                        <option value="">All statuses</option>
                        <option value="active">Active</option>
                        <option value="passive">Passive</option>
                        <option value="disconnected">Disconnected</option>
                        <option value="suspended">Suspended</option>
                    </SelectInput>
                    <div className="flex w-full items-end gap-2 sm:w-auto">
                        <TextInput
                            id="search"
                            label="Search"
                            placeholder="Customer name or phone"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            onKeyDown={(e) => e.key === 'Enter' && submitSearch()}
                            className="rounded-lg bg-white"
                        />
                        <Button type="button" variant="secondary" onClick={submitSearch} className="h-[38px]">
                            <IconSearch size={15} stroke={1.75} />
                            Search
                        </Button>
                    </div>
                    {isFiltering && <LoadingSpinner className="mb-2 text-slate-400" />}
                </div>
            </div>

            {canExport && billBatches.length > 0 && (
                <Card className="animate-fade-up mb-4" style={{ animationDelay: '0.28s' }}>
                    <CardHeader>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-sm font-semibold text-slate-900">Generated Bills — {period}</h2>
                            {billBatchesWorking && (
                                <span className="inline-flex items-center gap-1.5 text-xs font-medium text-blue-600">
                                    <LoadingSpinner className="h-3.5 w-3.5" />
                                    Generating… (runs in the background)
                                </span>
                            )}
                        </div>
                    </CardHeader>
                    <CardBody className="flex flex-col gap-4">
                        {billBatches.map((batch) => {
                            const working = batch.status === 'queued' || batch.status === 'processing';
                            const tone =
                                batch.status === 'completed'
                                    ? 'green'
                                    : batch.status === 'partial'
                                      ? 'yellow'
                                      : batch.status === 'failed'
                                        ? 'red'
                                        : batch.status === 'cancelled'
                                          ? 'slate'
                                          : 'blue';
                            return (
                                <div key={batch.uuid} className="rounded-lg border border-slate-200 p-3">
                                    <div className="mb-2 flex flex-wrap items-center gap-2">
                                        <Badge tone={tone}>
                                            {working ? (
                                                <IconClock size={12} className="mr-1 inline" stroke={2} />
                                            ) : batch.status === 'completed' ? (
                                                <IconCircleCheck size={12} className="mr-1 inline" stroke={2} />
                                            ) : (
                                                <IconAlertTriangle size={12} className="mr-1 inline" stroke={2} />
                                            )}
                                            {batch.status}
                                        </Badge>
                                        <span className="text-xs text-slate-500">
                                            {batch.total_bills} bills · {batch.total_zones} zones · {batch.template} ×{batch.density}
                                            {batch.delivery === 'not_sent' && ' · not sent on WhatsApp'}
                                            {batch.delivery === 'no_whatsapp' && ' · no WhatsApp number'}
                                        </span>
                                        <div className="ml-auto flex items-center gap-1">
                                            {working ? (
                                                <button
                                                    type="button"
                                                    onClick={() => cancelBillBatch(batch.uuid)}
                                                    className="rounded-md px-2 py-1 text-xs font-semibold text-amber-700 transition-colors hover:bg-amber-50"
                                                >
                                                    Cancel
                                                </button>
                                            ) : (
                                                <button
                                                    type="button"
                                                    onClick={() => clearBillBatch(batch.uuid)}
                                                    className="inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-semibold text-red-700 transition-colors hover:bg-red-50"
                                                >
                                                    <IconTrash size={13} stroke={1.75} />
                                                    Clear
                                                </button>
                                            )}
                                        </div>
                                    </div>

                                    {batch.error_message && (
                                        <p className="mb-2 text-xs text-red-600">{batch.error_message}</p>
                                    )}

                                    {working ? (
                                        <p className="text-xs text-slate-400">
                                            The PDFs are being rendered in the background. This panel refreshes itself.
                                        </p>
                                    ) : batch.status === 'cancelled' ? (
                                        <p className="text-xs text-slate-400">
                                            Run cancelled — its PDFs were discarded. Start a new generation when ready.
                                        </p>
                                    ) : batch.files.length === 0 ? (
                                        <p className="text-xs text-slate-400">No artifacts were produced.</p>
                                    ) : (
                                        <div className="flex flex-col gap-1">
                                            {batch.files.map((file) => (
                                                <a
                                                    key={file.uuid}
                                                    href={file.download_url}
                                                    download
                                                    className="flex items-center gap-2 rounded-md px-2 py-1.5 text-sm font-medium text-blue-700 transition-colors hover:bg-blue-50"
                                                >
                                                    {file.kind === 'bulk' ? (
                                                        <IconLayoutGrid size={16} stroke={1.75} />
                                                    ) : file.kind === 'zip' ? (
                                                        <IconFileTypeZip size={16} stroke={1.75} />
                                                    ) : (
                                                        <IconReceipt2 size={16} stroke={1.75} />
                                                    )}
                                                    <span>
                                                        {file.kind === 'bulk'
                                                            ? 'All zones — single bulk PDF'
                                                            : file.kind === 'zip'
                                                              ? 'All per-zone PDFs (ZIP)'
                                                              : `Zone: ${file.zone_name ?? 'Unzoned'}`}
                                                    </span>
                                                    <span className="text-xs font-normal text-slate-400">
                                                        {file.bill_count} bills
                                                        {file.page_count ? ` · ${file.page_count}p` : ''} ·{' '}
                                                        {formatBytes(file.size_bytes)}
                                                    </span>
                                                </a>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </CardBody>
                </Card>
            )}

            <div className="animate-fade-up" style={{ animationDelay: '0.3s' }}>
                {manuscripts.data.length === 0 ? (
                    <EmptyState title="No manuscripts for this period" description="Run the manuscript calculation to generate one." />
                ) : (
                    <>
                        <Table>
                            <TableHead>
                                <Th>#</Th>
                                <Th>Name</Th>
                                <Th>Code</Th>
                                <Th>Phone</Th>
                                <Th>Zone</Th>
                                <Th>Level</Th>
                                <Th>Bill</Th>
                                <Th>Arrears</Th>
                                <Th>Credit</Th>
                                <Th>Expiry</Th>
                                <Th>Total Bill</Th>
                                <Th>Status</Th>
                                <Th>Actions</Th>
                            </TableHead>
                            <TableBody>
                                {rows.map(({ manuscript, formattedBill, formattedArrears, formattedCredit, formattedTotalBill, arrearsCustomer }, index) => (
                                    <tr key={manuscript.customer_uuid} className="transition-colors hover:bg-slate-50">
                                        <Td>{(manuscripts.meta.current_page - 1) * manuscripts.meta.per_page + index + 1}</Td>
                                        <Td>{manuscript.customer_name}</Td>
                                        <Td className="font-mono text-xs uppercase">{manuscript.customer_code}</Td>
                                        <Td>{manuscript.phone ?? '—'}</Td>
                                        <Td>{manuscript.zone_name ?? '—'}</Td>
                                        <Td>{manuscript.level}</Td>
                                        <Td>{formattedBill}</Td>
                                        <Td>{formattedArrears}</Td>
                                        <Td>{formattedCredit}</Td>
                                        <Td>{prepaidCoverageLabel(manuscript)}</Td>
                                        <Td>{formattedTotalBill}</Td>
                                        <Td>
                                            <StatusBadge status={manuscript.status} />
                                        </Td>
                                        <Td>
                                            {/* Same Dropdown/DropdownItem/DropdownDivider kebab-menu pattern
                                                Customers/Index.tsx's Actions column uses — regroups this row's
                                                pre-existing Send Bill action alongside the new Adjust Arrears
                                                entry, one dropdown per row, distinctly labeled. */}
                                            <Dropdown label={`Actions for ${manuscript.customer_name}`}>
                                                {canRequestArrears && (
                                                    <DropdownItem
                                                        onClick={() => setAdjustCustomer(arrearsCustomer)}
                                                        icon={<IconScale size={16} stroke={1.75} />}
                                                    >
                                                        Adjust Arrears
                                                    </DropdownItem>
                                                )}
                                                {canSendBill && (
                                                    <>
                                                        {canRequestArrears && <DropdownDivider />}
                                                        {manuscript.wa_link ? (
                                                            // DropdownItem's `href` branch always renders through
                                                            // Inertia's <Link> (router.visit()), which would wrongly
                                                            // intercept this external wa.me URL instead of letting the
                                                            // browser open it in a new tab — the exact reason the
                                                            // original markup used a plain <a>. window.open() here
                                                            // preserves that same "opens in a new tab" behavior while
                                                            // still composing as a plain onClick DropdownItem.
                                                            <DropdownItem
                                                                onClick={() => {
                                                                    window.open(manuscript.wa_link!, '_blank', 'noopener,noreferrer');
                                                                    recordBillSent(manuscript.customer_uuid);
                                                                }}
                                                                icon={<IconBrandWhatsapp size={16} stroke={1.75} />}
                                                            >
                                                                Send Bill
                                                            </DropdownItem>
                                                        ) : manuscript.status !== 'active' ? (
                                                            // A null wa_link for a non-active customer is the
                                                            // server refusing to send a bill (owner decision,
                                                            // 2026-08 — BillNotificationService::composeMessage()),
                                                            // NOT a missing phone. Say so plainly; the server
                                                            // refusal in ManuscriptController::sendBill() stays
                                                            // the real guard.
                                                            <DropdownItem disabled icon={<IconBrandWhatsapp size={16} stroke={1.75} />}>
                                                                Customer not active
                                                            </DropdownItem>
                                                        ) : (
                                                            <DropdownItem disabled icon={<IconBrandWhatsapp size={16} stroke={1.75} />}>
                                                                No phone on file
                                                            </DropdownItem>
                                                        )}
                                                    </>
                                                )}
                                            </Dropdown>
                                        </Td>
                                    </tr>
                                ))}
                            </TableBody>
                        </Table>
                        <Pagination links={manuscripts.links} />
                    </>
                )}
            </div>

            <Modal open={deliveryOpen} onClose={() => setDeliveryOpen(false)} title={`Generate bills for ${period}`}>
                <div className="space-y-3">
                    <p className="text-sm text-slate-600">Which bills do you want to print?</p>
                    {DELIVERY_CHOICES.map((choice) => (
                        <label
                            key={choice.value}
                            className={`flex cursor-pointer items-start gap-3 rounded-lg border p-3 ${
                                delivery === choice.value ? 'border-blue-500 bg-blue-50' : 'border-slate-200'
                            }`}
                        >
                            <input
                                type="radio"
                                name="delivery"
                                value={choice.value}
                                checked={delivery === choice.value}
                                onChange={() => setDelivery(choice.value)}
                                className="mt-1"
                            />
                            <span className="flex-1">
                                <span className="flex items-center justify-between gap-2">
                                    <span className="text-sm font-semibold text-slate-800">{choice.label}</span>
                                    <Badge tone="slate">
                                        {billDelivery ? `${billDelivery[choice.value].toLocaleString()} to print` : '…'}
                                    </Badge>
                                </span>
                                <span className="mt-0.5 block text-xs text-slate-500">{choice.hint}</span>
                            </span>
                        </label>
                    ))}
                    {billDelivery && (
                        <p className="text-xs text-slate-500">
                            {billDelivery.sent.toLocaleString()} of {billDelivery.all.toLocaleString()} bills already sent on WhatsApp.{' '}
                            <a href="/to-send" className="font-medium text-blue-600 hover:underline">
                                Open To send
                            </a>
                            . Customers who asked for a paper bill are always printed.
                        </p>
                    )}
                    <div className="flex justify-end gap-2 pt-2">
                        <Button type="button" variant="secondary" onClick={() => setDeliveryOpen(false)}>
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            onClick={generateBills}
                            disabled={generatingBills || (billDelivery !== undefined && billDelivery[delivery] === 0)}
                        >
                            <IconReceipt2 size={16} stroke={1.75} />
                            Generate
                        </Button>
                    </div>
                </div>
            </Modal>

            <BlankBillsModal
                open={blankBillsOpen}
                onClose={() => setBlankBillsOpen(false)}
                period={period}
                zones={zones}
                zoneUuid={filters.zone_uuid}
            />

            <Modal open={confirmOpen} onClose={closeConfirm} title="Run Manuscript Calculation">
                <div className="flex flex-col gap-3">
                    {/* A run for this month already waiting blocks a new one — say so before the click (owner, 2026-11-30). */}
                    {preRunReview.data?.waiting_run && <WaitingRunsBanner runs={[preRunReview.data.waiting_run]} />}

                    <PreRunReviewPanel
                        period={calculateForm.data.period}
                        loading={preRunReview.loading}
                        error={preRunReview.error}
                        data={preRunReview.data}
                        onReload={preRunReview.reload}
                    />

                    <div className="flex gap-3 rounded-lg bg-amber-100 p-3 ring-1 ring-inset ring-amber-300">
                        <IconAlertTriangle size={20} stroke={1.75} className="mt-0.5 shrink-0 text-amber-600" />
                        <p className="text-sm text-amber-800">
                            This is a real, consequential action. It <strong>overwrites the existing manuscript</strong> for period{' '}
                            <strong>{calculateForm.data.period}</strong> — recalculating bills, arrears and credit for every
                            customer from live billing data. Export the current manuscript first if you need a record of it.
                            This action cannot be undone.
                        </p>
                    </div>

                    {/* Escalation for the ManuscriptRerunGuard rejection (task-scheduler.md's
                        2026-08-27 stage 3 addendum) — a validation error on `period` means a
                        published run already exists for this period. Resubmitting with
                        confirmed_rerun:true requires the admin to explicitly check this box
                        first; it is never set automatically. */}
                    {rerunBlocked && (
                        <div className="rounded-lg border border-red-300 bg-red-50 p-3">
                            <p className="text-sm text-red-800">{calculateForm.errors.period}</p>
                            <label className="mt-2 flex items-start gap-2 text-sm text-red-900">
                                <input
                                    type="checkbox"
                                    checked={calculateForm.data.confirmed_rerun}
                                    onChange={(e) => calculateForm.setData('confirmed_rerun', e.target.checked)}
                                    className="mt-0.5 h-4 w-4 rounded border-red-300 text-red-600 focus:ring-red-600"
                                />
                                I understand this period was already calculated and published, and I want to recompute it
                                anyway.
                            </label>
                        </div>
                    )}

                    {/* The OTHER validation error `period` can carry: a run for this period is
                        still queued/pending_review right now (idx_command_runs_period_inflight,
                        surfaced via ManuscriptGenerationBatchService::dispatch()'s unique-violation
                        catch). No checkbox here — confirmed_rerun does not bypass this lock, only
                        ManuscriptRerunGuard, so resubmitting after checking it would just hit this
                        exact same error again. Point the admin at the one real way to clear a stuck
                        run instead. */}
                    {inFlightBlocked && (
                        <div className="rounded-lg border border-red-300 bg-red-50 p-3">
                            <p className="text-sm text-red-800">{calculateForm.errors.period}</p>
                            <p className="mt-2 text-sm text-red-900">
                                If that run is genuinely stuck (not actively progressing), a{' '}
                                <span className="font-semibold">super/admin</span> can cancel it from{' '}
                                <a href="/settings/command-runs" target="_blank" rel="noreferrer" className="underline">
                                    Settings → Command Runs
                                </a>{' '}
                                to free this period up again.
                            </p>
                        </div>
                    )}
                </div>
                <div className="mt-4 flex justify-end gap-2">
                    <Button variant="secondary" onClick={closeConfirm} disabled={calculateForm.processing}>
                        Cancel
                    </Button>
                    <Button
                        variant="danger"
                        onClick={submitCalculate}
                        disabled={
                            calculateForm.processing ||
                            !reviewSettled ||
                            (rerunBlocked && !calculateForm.data.confirmed_rerun) ||
                            inFlightBlocked
                        }
                    >
                        {calculateForm.processing ? (
                            <>
                                <LoadingSpinner />
                                Running…
                            </>
                        ) : (
                            'Yes, Run Calculation'
                        )}
                    </Button>
                </div>
            </Modal>

            {/* Rendered here, outside the table/Dropdown, so clicking the
                menu item (which closes the Dropdown) can't unmount it.
                Keyed by uuid + only mounted while a target is selected, so
                each open starts with a clean form for the right customer. */}
            {adjustCustomer && (
                <ArrearsAdjustmentModal
                    key={adjustCustomer.uuid}
                    customer={adjustCustomer}
                    open
                    onClose={() => setAdjustCustomer(null)}
                />
            )}
        </AppLayout>
    );
}
