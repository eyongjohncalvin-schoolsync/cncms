import { Head, Link, router, usePage } from '@inertiajs/react';
import { useMemo, useState, type ComponentType } from 'react';
import {
    IconCash,
    IconMail,
    IconSend,
    IconFileDescription,
    IconPrinter,
    IconReceipt2,
    IconWallet,
    IconMapPin,
    IconPhone,
    IconGauge,
    IconFileText,
    IconAlertTriangle,
    IconArchive,
    IconEdit,
    IconRestore,
    IconUserCircle,
    IconCalendarTime,
    IconClipboardList,
    IconScale,
    IconFileExport,
    IconFileTypePdf,
    IconFileSpreadsheet,
    IconBroadcast,
} from '@tabler/icons-react';
import { AppLayout } from '@/layouts/AppLayout';
import { Button } from '@/components/ui/Button';
import { Dropdown, DropdownItem } from '@/components/ui/Dropdown';
import { Card, CardBody, CardHeader } from '@/components/ui/Card';
import { StatCard } from '@/components/ui/StatCard';
import { Table, TableHead, TableBody, Th, Td } from '@/components/ui/Table';
import { EmptyState } from '@/components/ui/EmptyState';
import { Badge } from '@/components/ui/Badge';
import { StatusBadge, VerificationBadge, ArrearsAdjustmentStatusBadge } from '@/components/shared/StatusBadge';
import { CustomerStatusActions } from '@/components/customers/CustomerStatusActions';
import { ArrearsAdjustmentModal } from '@/components/customers/ArrearsAdjustmentModal';
import { ArchiveCustomerModal } from '@/components/customers/ArchiveCustomerModal';
import { InstallationCard } from '@/components/customers/InstallationCard';
import { LateRegistrationCard } from '@/components/customers/LateRegistrationCard';
import { OneOffChargesCard } from '@/components/customers/OneOffChargesCard';
import { FreeMonthsCard } from '@/components/customers/FreeMonthsCard';
import { BillCancellationsCard } from '@/components/customers/BillCancellationsCard';
import { FieldInstallationCard } from '@/components/customers/FieldInstallationCard';
import { paymentPurposeLabel } from '@/lib/paymentPurpose';
import { formatCurrency } from '@/lib/formatCurrency';
import { hasPermission, useCan } from '@/lib/permissions';
import { prepaidCoverageLabel } from '@/lib/prepaidCoverageLabel';
import type { CustomerDetail, PageProps } from '@/types';

function initials(name: string): string {
    const parts = name.trim().split(/\s+/).filter(Boolean);
    if (parts.length === 0) return '?';
    return parts
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('');
}

interface CustomerBill {
    period: string;
    number: string;
    monthly_charge: string;
    amount_due: string;
    paid: string;
    status: 'paid' | 'partly_paid' | 'unpaid' | 'nothing_due';
    balance: string;
    prepaid_months_remaining: number;
}

const billStatus: Record<CustomerBill['status'], { label: string; className: string }> = {
    paid: { label: 'Paid', className: 'bg-green-100 text-green-800' },
    partly_paid: { label: 'Part paid', className: 'bg-amber-100 text-amber-800' },
    unpaid: { label: 'Unpaid', className: 'bg-red-100 text-red-800' },
    nothing_due: { label: 'Nothing due', className: 'bg-slate-100 text-slate-600' },
};

function monthLabel(period: string): string {
    const [year, month] = period.split('-').map(Number);
    return new Date(year, month - 1, 1).toLocaleDateString('en-GB', { month: 'short', year: 'numeric' });
}

export default function CustomersShow({ customer, bills = [] }: { customer: CustomerDetail; bills?: CustomerBill[] }) {
    const { auth } = usePage<PageProps>().props;
    // RBAC v2 Wave 4: CustomerPolicy::archive/restore/delete → `customers.archive`.
    const canArchive = hasPermission(auth.user?.permissions, 'customers.archive');
    const canPrintBill = hasPermission(auth.user?.permissions, 'customers.print_bill');
    const can = useCan();
    // "Export full record" — a full unredacted data dump gated
    // `customers.export_record` (super/admin only). Prefer the shared
    // permissions list; the `can_export_record` prop resolves the same
    // thing server-side and is the fallback.
    const canExportRecord =
        hasPermission(auth.user?.permissions, 'customers.export_record') || customer.can_export_record;
    const isArchived = Boolean(customer.archived_at);
    const [archiveOpen, setArchiveOpen] = useState(false);

    // A real browser navigation (not an Inertia visit) so the server's
    // Content-Disposition: attachment actually downloads the file.
    const exportRecordMenu = canExportRecord ? (
        <Dropdown
            align="end"
            label="Export full customer record"
            trigger={
                <span className="inline-flex items-center justify-center gap-1.5 rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">
                    <IconFileExport size={16} stroke={1.75} />
                    Export Record
                </span>
            }
        >
            <DropdownItem
                icon={<IconFileTypePdf size={16} stroke={1.75} />}
                onClick={() => window.location.assign(`/customers/${customer.uuid}/record-export/pdf`)}
            >
                As PDF
            </DropdownItem>
            <DropdownItem
                icon={<IconFileSpreadsheet size={16} stroke={1.75} />}
                onClick={() => window.location.assign(`/customers/${customer.uuid}/record-export/xlsx`)}
            >
                As spreadsheet
            </DropdownItem>
        </Dropdown>
    ) : null;

    const pendingAdjustments = useMemo(
        () => customer.arrears_adjustments.filter((a) => a.status === 'pending' || a.status === 'pending_second_approval').length,
        [customer.arrears_adjustments],
    );

    // Derived, formatted values are recomputed only when the underlying
    // customer/manuscript/payments data changes, not on unrelated re-renders.
    const formattedBill = useMemo(() => formatCurrency(customer.bill), [customer.bill]);

    const manuscript = useMemo(() => {
        if (!customer.manuscript) {
            return null;
        }

        return {
            period: customer.manuscript.period,
            bill: formatCurrency(customer.manuscript.bill),
            arrears: formatCurrency(customer.manuscript.total_arrears),
            credit: formatCurrency(customer.manuscript.credit),
            totalBill: formatCurrency(customer.manuscript.total_bill),
            expires: prepaidCoverageLabel(customer.manuscript),
        };
    }, [customer.manuscript]);

    // references/prepaid-pause-handling.md section 5: a passive note near the
    // status badge — visible only while suspended/disconnected with an
    // active prepaid window on file — telling any staff member which of the
    // two preservation states currently applies, without having to check
    // settings/logs. Absent entirely for 'active'/'passive' customers, or
    // any customer with no `payment_expiration` at all.
    const prepaidStatusNote = useMemo(() => {
        const paymentExpiration = customer.manuscript?.payment_expiration ?? null;

        if (!paymentExpiration) {
            return null;
        }

        if (customer.status === 'disconnected') {
            return 'Prepaid time will resume on reconnection.';
        }

        if (customer.status === 'suspended') {
            if (customer.prepaid_paused) {
                const expiresLabel = new Date(paymentExpiration).toLocaleDateString();
                const pausedSince = customer.status_changed_at ? new Date(customer.status_changed_at).toLocaleDateString() : null;

                return pausedSince
                    ? `Prepaid through ${expiresLabel} — paused since ${pausedSince}.`
                    : `Prepaid through ${expiresLabel} — paused.`;
            }

            return 'Prepaid clock is still running.';
        }

        return null;
    }, [customer.status, customer.prepaid_paused, customer.status_changed_at, customer.manuscript]);

    const recentPayments = useMemo(
        () =>
            customer.recent_payments.map((payment) => ({
                ...payment,
                formattedDate: new Date(payment.created_at).toLocaleDateString(),
                formattedAmount: formatCurrency(payment.amount),
                formattedCredit: formatCurrency(payment.credit),
            })),
        [customer.recent_payments],
    );

    return (
        <AppLayout title={customer.name} breadcrumbs={[{ label: 'Customers', href: '/customers' }, { label: customer.name }]}>
            <Head title={customer.name} />

            {/* Profile Header */}
            <div className="animate-fade-up mb-8">
                <div className="flex flex-col gap-6 lg:flex-row lg:items-start lg:justify-between">
                    <div className="flex items-start gap-4">
                        <div className="relative shrink-0">
                            <div className="absolute inset-0 rounded-2xl bg-linear-to-br from-indigo-500 to-indigo-600 opacity-20 blur-lg"></div>
                            <span className="relative inline-flex h-14 w-14 items-center justify-center rounded-2xl bg-linear-to-br from-indigo-500 to-indigo-600 text-lg font-semibold text-white shadow-lg shadow-indigo-500/25">
                                {initials(customer.name)}
                            </span>
                        </div>
                        <div>
                            <div className="flex flex-wrap items-center gap-2.5">
                                <h1 className="font-display text-3xl font-semibold tracking-tight text-slate-900">{customer.name}</h1>
                                <StatusBadge status={customer.status} />
                                <Badge tone="blue">{customer.level}</Badge>
                                {customer.level === 'Vip' && !customer.vip_billed && <Badge tone="yellow">Not billed</Badge>}
                            </div>
                            {prepaidStatusNote && <p className="mt-1 text-xs text-slate-500">{prepaidStatusNote}</p>}
                            <p className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-slate-500">
                                <span className="inline-flex items-center gap-1.5">
                                    <IconMapPin size={14} stroke={1.75} />
                                    {customer.zone_name}
                                    {customer.location ? ` · ${customer.location}` : ''}
                                </span>
                                {customer.phone && (
                                    <span className="inline-flex items-center gap-1.5">
                                        <IconPhone size={14} stroke={1.75} />
                                        {customer.phone}
                                    </span>
                                )}
                            </p>
                        </div>
                    </div>

                    {!isArchived && (
                        <div className="flex flex-wrap items-center gap-2 lg:justify-end">
                            {exportRecordMenu}
                            {(can('customers.change_status') || can('customers.disconnect_zone')) && <CustomerStatusActions customer={customer} />}
                            {can('arrears.request') && <ArrearsAdjustmentModal customer={customer} />}
                            {/* Bills only ever print for an active customer — a
                                disconnected/suspended/passive customer is frozen
                                with a 0 total_bill (owner decision, 2026-08). The
                                server (CustomerController::printBill) is the real
                                guard; this just hides a button that would only
                                bounce back with an error. */}
                            {customer.status === 'active' && canPrintBill && (
                                <a
                                    href={`/customers/${customer.uuid}/bill/print`}
                                    target="_blank"
                                    rel="noreferrer"
                                    title="Print bill"
                                    className="inline-flex items-center justify-center gap-1.5 rounded-lg bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
                                >
                                    <IconPrinter size={16} stroke={2} />
                                    Print Bill
                                </a>
                            )}
                            {can('customers.update') && (
                                <Link
                                    href={`/customers/${customer.uuid}/edit`}
                                    className="inline-flex items-center justify-center gap-1.5 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white shadow-lg shadow-slate-900/10 hover:bg-slate-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-slate-600"
                                >
                                    <IconEdit size={16} stroke={1.75} />
                                    Edit
                                </Link>
                            )}
                            {canArchive && (
                                <Button
                                    type="button"
                                    variant="warning"
                                    onClick={() => setArchiveOpen(true)}
                                    className="px-4 py-2.5 text-sm font-semibold"
                                >
                                    <IconArchive size={16} stroke={1.75} />
                                    Archive
                                </Button>
                            )}
                        </div>
                    )}
                </div>

                {isArchived && (
                    <div className="mt-5 flex flex-col gap-3 rounded-lg border border-amber-200 bg-amber-50 p-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex gap-3 text-sm text-amber-900">
                            <IconArchive size={18} stroke={1.75} className="mt-0.5 shrink-0 text-amber-600" />
                            <div>
                                <p className="font-semibold">
                                    This customer was archived
                                    {customer.archived_at ? ` on ${new Date(customer.archived_at).toLocaleDateString()}` : ''}
                                    {customer.archived_by_name ? ` by ${customer.archived_by_name}` : ''}.
                                </p>
                                {customer.archived_reason && <p className="mt-0.5">Reason: {customer.archived_reason}</p>}
                                <p className="mt-1 text-xs text-amber-700">
                                    Their billing history below is read-only and kept for auditing.
                                </p>
                            </div>
                        </div>
                        <div className="flex shrink-0 flex-wrap items-center gap-2">
                            {exportRecordMenu}
                            {canArchive && (
                                <Button
                                    type="button"
                                    variant="secondary"
                                    className="px-4 py-2.5 text-sm font-semibold"
                                    onClick={() => {
                                        if (confirm(`Restore ${customer.name}? They will reappear in the register and the next manuscript run.`)) {
                                            router.patch(`/customers/${customer.uuid}/restore`, {}, { preserveScroll: true });
                                        }
                                    }}
                                >
                                    <IconRestore size={16} stroke={1.75} />
                                    Restore customer
                                </Button>
                            )}
                        </div>
                    </div>
                )}
            </div>

            {/* Registered by a field agent offline (installation phase 3):
                the proposal, the money taken, and Activate / Reject. */}
            {customer.field_installation && (
                <div className="animate-fade-up mb-4">
                    <FieldInstallationCard customerUuid={customer.uuid} zoneUuid={customer.zone_uuid} field={customer.field_installation} />
                </div>
            )}

            {/* Coverage line (installation phase 2): FREE vs PREPAID vs first bill. */}
            {customer.coverage?.label && (
                <div className="animate-fade-up mb-4 rounded-xl border border-emerald-100 bg-emerald-50/70 px-4 py-2.5 text-sm font-medium text-emerald-900">
                    {customer.coverage.label}
                </div>
            )}

            {/* Stat Callouts */}
            <div className="animate-fade-up mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4" style={{ animationDelay: '0.05s' }}>
                <StatCard label="Monthly Bill" value={formattedBill} icon={<IconCash size={20} stroke={1.75} />} tone="blue" />
                {manuscript ? (
                    <>
                        <StatCard label="Arrears" value={manuscript.arrears} icon={<IconReceipt2 size={20} stroke={1.75} />} tone="red" />
                        <StatCard label="Credit" value={manuscript.credit} icon={<IconWallet size={20} stroke={1.75} />} tone="green" />
                        <StatCard
                            label="Total Bill"
                            value={manuscript.totalBill}
                            hint={`Period: ${manuscript.period}`}
                            icon={<IconFileDescription size={20} stroke={1.75} />}
                            tone="purple"
                        />
                    </>
                ) : (
                    <div className="sm:col-span-2 lg:col-span-3">
                        <EmptyState title="No manuscript calculated yet" description="Billing figures will appear here once a manuscript run includes this customer." />
                    </div>
                )}
            </div>

            {/* Body */}
            <div className="animate-fade-up grid grid-cols-1 gap-6 lg:grid-cols-3" style={{ animationDelay: '0.1s' }}>
                <Card className="lg:col-span-1">
                    <CardHeader className="border-b border-slate-100">
                        <div className="flex items-center gap-3">
                            <span className="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
                                <IconUserCircle size={18} stroke={1.75} />
                            </span>
                            <div>
                                <h3 className="text-base font-semibold text-slate-900">Contact &amp; Details</h3>
                                <p className="mt-0.5 text-xs text-slate-500">Profile information on file</p>
                            </div>
                        </div>
                    </CardHeader>
                    <CardBody className="flex flex-col gap-4 p-6">
                        <Field icon={IconPhone} label="Phone" value={customer.phone ?? '—'} />
                        <Field icon={IconMail} label="Email" value={customer.email ?? '—'} />
                        <Field
                            icon={IconSend}
                            label="Receipts by"
                            value={{ whatsapp: 'WhatsApp', email: 'Email', print: 'Printed receipt' }[customer.preferred_channel ?? 'whatsapp']}
                        />
                        <Field icon={IconMapPin} label="Zone" value={customer.zone_name} />
                        <Field icon={IconMapPin} label="Location" value={customer.location ?? '—'} />
                        <Field icon={IconGauge} label="Level" value={customer.level} />
                        <Field icon={IconFileText} label="Description" value={customer.description ?? '—'} />
                        {customer.status_reason && (
                            <Field icon={IconAlertTriangle} label="Status Reason" value={customer.status_reason.replace(/_/g, ' ')} />
                        )}
                        {customer.status_note && <Field icon={IconAlertTriangle} label="Status Note" value={customer.status_note} />}
                    </CardBody>
                </Card>

                <Card className="lg:col-span-2">
                    <CardHeader className="border-b border-slate-100">
                        <div className="flex items-center gap-3">
                            <span className="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-amber-50 text-amber-600">
                                <IconClipboardList size={18} stroke={1.75} />
                            </span>
                            <div>
                                <h3 className="text-base font-semibold text-slate-900">Latest Manuscript</h3>
                                <p className="mt-0.5 text-xs text-slate-500">Most recent billing period on record</p>
                            </div>
                        </div>
                    </CardHeader>
                    <CardBody className="p-6">
                        {manuscript ? (
                            <div className="grid grid-cols-2 gap-6 sm:grid-cols-3">
                                <Field icon={IconCalendarTime} label="Period" value={manuscript.period} />
                                <Field icon={IconCash} label="Bill" value={manuscript.bill} />
                                <Field icon={IconCalendarTime} label="Expires" value={manuscript.expires} />
                            </div>
                        ) : (
                            <EmptyState title="No manuscript calculated yet" />
                        )}
                    </CardBody>
                </Card>
            </div>

            {/* Bills (each month's bill is the invoice) + statement of account. */}
            <div className="animate-fade-up mt-6" style={{ animationDelay: '0.12s' }}>
                <Card>
                    <CardHeader className="border-b border-slate-100">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="flex items-center gap-3">
                                <span className="inline-flex h-9 w-9 items-center justify-center rounded-lg bg-amber-50 text-amber-600">
                                    <IconFileDescription size={18} stroke={1.75} />
                                </span>
                                <div>
                                    <h3 className="text-base font-semibold text-slate-900">Bills &amp; statement</h3>
                                    <p className="mt-0.5 text-xs text-slate-500">Each month's bill and whether it has been paid</p>
                                </div>
                            </div>
                            {canPrintBill && (
                                <div className="flex flex-wrap gap-2">
                                    {[6, 12, 24].map((months) => (
                                        <a
                                            key={months}
                                            href={`/customers/${customer.uuid}/statement?months=${months}`}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex items-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 shadow-sm ring-1 ring-inset ring-slate-300 hover:bg-slate-50"
                                        >
                                            <IconPrinter size={15} stroke={2} /> Statement · {months} months
                                        </a>
                                    ))}
                                </div>
                            )}
                        </div>
                    </CardHeader>
                    <CardBody className="p-0">
                        {bills.length === 0 ? (
                            <div className="p-6">
                                <EmptyState title="No bills yet" description="Bills appear after this customer's first billing run." />
                            </div>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="min-w-full text-sm">
                                    <thead className="bg-slate-50 text-left text-xs font-semibold tracking-wide text-slate-500 uppercase">
                                        <tr>
                                            <th className="px-4 py-2">Month</th>
                                            <th className="px-4 py-2">Bill no.</th>
                                            <th className="px-4 py-2 text-right">Amount due</th>
                                            <th className="px-4 py-2 text-right">Paid toward it</th>
                                            <th className="px-4 py-2">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {bills.map((bill) => (
                                            <tr key={bill.period}>
                                                <td className="px-4 py-2 whitespace-nowrap text-slate-700">{monthLabel(bill.period)}</td>
                                                <td className="px-4 py-2 font-mono text-xs whitespace-nowrap text-slate-600">{bill.number}</td>
                                                <td className="px-4 py-2 text-right whitespace-nowrap tabular-nums">{formatCurrency(bill.amount_due)}</td>
                                                <td className="px-4 py-2 text-right whitespace-nowrap tabular-nums">{formatCurrency(bill.paid)}</td>
                                                <td className="px-4 py-2 whitespace-nowrap">
                                                    <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${billStatus[bill.status].className}`}>{billStatus[bill.status].label}</span>
                                                    {bill.prepaid_months_remaining > 0 && (
                                                        <span className="ml-2 text-xs text-slate-500">{bill.prepaid_months_remaining} prepaid month(s) left</span>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </CardBody>
                </Card>
            </div>

            {/* Services — services.md section 8. `customer.services` is only
                present when the show payload eager-loaded subscriptions
                (always true for CustomerController::show()); the empty-
                array fallback just keeps this defensive for any future
                caller of this same component. */}
            <div className="animate-fade-up mt-6" style={{ animationDelay: '0.13s' }}>
                <Card>
                    <CardHeader className="border-b border-slate-100">
                        <div className="flex items-center gap-3">
                            <span className="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-blue-50 text-blue-600">
                                <IconBroadcast size={18} stroke={1.75} />
                            </span>
                            <div>
                                <h3 className="text-base font-semibold text-slate-900">Services</h3>
                                <p className="mt-0.5 text-xs text-slate-500">What this customer has applied for — the monthly bill above is their total</p>
                            </div>
                        </div>
                    </CardHeader>
                    <CardBody className="p-6">
                        {customer.services && customer.services.length > 0 ? (
                            <ul className="divide-y divide-slate-100">
                                {customer.services.map((service) => (
                                    <li
                                        key={`${service.service_uuid}:${service.service_variant_uuid ?? 'base'}`}
                                        className={`flex items-center justify-between py-2.5 text-sm ${service.service_variant_uuid ? 'pl-5' : ''}`}
                                    >
                                        <span className={service.service_variant_uuid ? 'text-slate-600' : 'font-medium text-slate-900'}>
                                            {service.service_variant_uuid ? service.service_variant_name : service.service_name}
                                        </span>
                                        <span className="font-medium text-slate-700 tabular-nums">{formatCurrency(service.price)}</span>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <EmptyState title="No services on file" description="This customer predates the services feature or has none recorded yet." />
                        )}
                    </CardBody>
                </Card>
            </div>

            {/* Installation fees — a separate balance, never in the monthly total
                or arrears (docs/plans/installation-and-promotions.md, D1). */}
            {customer.installation?.late && (
                <div className="animate-fade-up mt-6" style={{ animationDelay: '0.13s' }}>
                    <LateRegistrationCard customerUuid={customer.uuid} late={customer.installation.late} />
                </div>
            )}

            {customer.installation && (
                <div className="animate-fade-up mt-6" style={{ animationDelay: '0.14s' }}>
                    <InstallationCard customerUuid={customer.uuid} installation={customer.installation} />
                </div>
            )}

            {/* Relocation and re-installation fees — the same separate balance. */}
            {customer.one_off_charges && (customer.one_off_charges.charges.length > 0 || customer.one_off_charges.can_relocate || customer.one_off_charges.can_reinstall) && (
                <div className="animate-fade-up mt-6" style={{ animationDelay: '0.142s' }}>
                    <OneOffChargesCard customerUuid={customer.uuid} zoneUuid={customer.zone_uuid} location={customer.location} oneOff={customer.one_off_charges} />
                </div>
            )}

            {/* Free months (installation offer / compensation) and the
                coverage line — installation phase 2. */}
            {customer.free_months && (
                <div className="animate-fade-up mt-6" style={{ animationDelay: '0.145s' }}>
                    <FreeMonthsCard customerUuid={customer.uuid} freeMonths={customer.free_months} coverage={customer.coverage} />
                </div>
            )}

            {/* Cancelling a bill sent by mistake — only for someone who asks for or decides them. */}
            {customer.bill_cancellations && (
                <div className="animate-fade-up mt-6" style={{ animationDelay: '0.147s' }}>
                    <BillCancellationsCard customerUuid={customer.uuid} billCancellations={customer.bill_cancellations} />
                </div>
            )}

            {/* Only for a role that may see payments (the server sends none otherwise). */}
            <div className="animate-fade-up mt-6" style={{ animationDelay: '0.15s' }} hidden={!can('payments.view')}>
                <Card className="p-0">
                    <CardHeader className="border-b border-slate-100">
                        <div className="flex items-center gap-3">
                            <span className="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600">
                                <IconReceipt2 size={18} stroke={1.75} />
                            </span>
                            <div>
                                <h3 className="text-base font-semibold text-slate-900">Recent Payments</h3>
                                <p className="mt-0.5 text-xs text-slate-500">Latest transactions recorded for this customer</p>
                            </div>
                        </div>
                    </CardHeader>
                    {recentPayments.length === 0 ? (
                        <div className="p-4">
                            <EmptyState title="No payments recorded" />
                        </div>
                    ) : (
                        <Table>
                            <TableHead>
                                <Th>Date</Th>
                                <Th>Amount</Th>
                                <Th>Credit</Th>
                                <Th>Frequency</Th>
                                <Th>For</Th>
                                <Th>Verification</Th>
                            </TableHead>
                            <TableBody>
                                {recentPayments.map((payment) => (
                                    <tr key={payment.uuid} className="transition-colors hover:bg-slate-50/75">
                                        <Td>{payment.formattedDate}</Td>
                                        <Td>{payment.formattedAmount}</Td>
                                        <Td>{payment.formattedCredit}</Td>
                                        <Td className="capitalize">{payment.frequency}</Td>
                                        <Td>{paymentPurposeLabel(payment.purpose)}</Td>
                                        <Td>
                                            <VerificationBadge status={payment.verification_status} />
                                        </Td>
                                    </tr>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </Card>
            </div>

            {/* Arrears Adjustments — a separate block from Recent Payments above,
                never interleaved rows, per this feature's design doc. Only for
                a role that may see arrears adjustments. */}
            <div className="animate-fade-up mt-6" style={{ animationDelay: '0.2s' }} hidden={!can('arrears.view')}>
                <Card className="p-0">
                    <CardHeader className="border-b border-slate-100">
                        <div className="flex items-center gap-3">
                            <span className="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-purple-50 text-purple-600">
                                <IconScale size={18} stroke={1.75} />
                            </span>
                            <div>
                                <h3 className="text-base font-semibold text-slate-900">Arrears Adjustments</h3>
                                <p className="mt-0.5 text-xs text-slate-500">Ledger corrections requested for this customer</p>
                            </div>
                        </div>
                    </CardHeader>
                    {customer.arrears_adjustments.length === 0 ? (
                        <div className="p-4">
                            <EmptyState title="No arrears adjustments requested" />
                        </div>
                    ) : (
                        <Table>
                            <TableHead>
                                <Th>Period</Th>
                                <Th>Target</Th>
                                <Th>Direction</Th>
                                <Th>Amount</Th>
                                <Th>Reason</Th>
                                <Th>Requested By</Th>
                                <Th>Status</Th>
                            </TableHead>
                            <TableBody>
                                {customer.arrears_adjustments.map((adjustment) => (
                                    <tr key={adjustment.uuid} className="transition-colors hover:bg-slate-50/75">
                                        <Td>{adjustment.target_period}</Td>
                                        <Td className="capitalize">{adjustment.target ?? 'arrears'}</Td>
                                        <Td className="capitalize">{adjustment.direction}</Td>
                                        <Td>{formatCurrency(adjustment.amount)}</Td>
                                        <Td className="capitalize">{adjustment.reason_category.replace(/_/g, ' ')}</Td>
                                        <Td>{adjustment.requested_by_name ?? '—'}</Td>
                                        <Td>
                                            <ArrearsAdjustmentStatusBadge status={adjustment.status} />
                                        </Td>
                                    </tr>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </Card>
            </div>

            {canArchive && !isArchived && (
                <ArchiveCustomerModal
                    open={archiveOpen}
                    onClose={() => setArchiveOpen(false)}
                    customer={{
                        uuid: customer.uuid,
                        name: customer.name,
                        arrears: customer.manuscript?.total_arrears ?? null,
                        credit: customer.manuscript?.credit ?? null,
                        pendingAdjustments,
                    }}
                />
            )}
        </AppLayout>
    );
}

function Field({ icon: Icon, label, value }: { icon?: ComponentType<{ size?: number; stroke?: number; className?: string }>; label: string; value: string }) {
    return (
        <div>
            <p className="flex items-center gap-1.5 text-xs font-medium tracking-wide text-slate-400 uppercase">
                {Icon && <Icon size={12} stroke={1.75} />}
                {label}
            </p>
            <p className="mt-0.5 text-sm text-slate-800">{value}</p>
        </div>
    );
}
