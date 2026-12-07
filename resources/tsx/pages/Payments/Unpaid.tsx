import { Head, Link, router } from '@inertiajs/react';
import { IconBrandWhatsapp } from '@tabler/icons-react';
import { useState, type FormEvent } from 'react';
import { AppLayout } from '@/layouts/AppLayout';
import { SelectInput } from '@/components/ui/SelectInput';
import { TextInput } from '@/components/ui/TextInput';
import { Card } from '@/components/ui/Card';
import { StatCard } from '@/components/ui/StatCard';
import { Table, TableHead, TableBody, Th, Td } from '@/components/ui/Table';
import { Pagination } from '@/components/ui/Pagination';
import { EmptyState } from '@/components/ui/EmptyState';
import { LoadingSpinner } from '@/components/ui/LoadingSpinner';
import { formatCurrency } from '@/lib/formatCurrency';
import type { PaginatedResponse, UnpaidCustomer, UnpaidSummary } from '@/types';

type Tab = 'unpaid' | 'owing' | 'pending';

interface PaymentsUnpaidProps {
    month: string;
    currentMonth: string;
    filters: { zone_uuid: string | null; tab: Tab; search: string | null; not_reminded: boolean };
    summary: UnpaidSummary;
    customers: PaginatedResponse<UnpaidCustomer>;
    zones: { uuid: string; name: string }[];
    canRecordPayment: boolean;
    canRemind: boolean;
}

function monthLabel(month: string): string {
    const [year, monthNumber] = month.split('-').map(Number);

    return new Date(year, monthNumber - 1, 1).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
}

/**
 * "Not paid yet" (owner, 2026-11-28): who has not paid a month's bill, live,
 * before the next manuscript is generated. Same rule as the next run
 * (UnpaidCustomersController / ManuscriptPreRunReviewService::unpaidForBillMonth):
 * no payment since that month's bills went out, no prepaid months, no credit
 * covering the bill. Customers whose payment is recorded but not yet verified
 * are on their own tab.
 */
export default function PaymentsUnpaid({ month, currentMonth, filters, summary, customers, zones, canRecordPayment, canRemind }: PaymentsUnpaidProps) {
    const [loading, setLoading] = useState(false);
    const [search, setSearch] = useState(filters.search ?? '');

    function visit(changes: Partial<{ month: string; zone_uuid: string | null; tab: Tab; search: string | null; not_reminded: boolean }>) {
        const { not_reminded: notReminded = filters.not_reminded, ...rest } = changes;
        const params = {
            month,
            zone_uuid: filters.zone_uuid,
            tab: filters.tab,
            search: filters.search,
            ...rest,
            not_reminded: notReminded ? '1' : null,
        };

        router.get(
            '/payments/unpaid',
            Object.fromEntries(Object.entries(params).filter(([, value]) => value !== null && value !== '')),
            {
                preserveState: true,
                replace: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            },
        );
    }

    function submitSearch(event: FormEvent) {
        event.preventDefault();
        visit({ search: search.trim() || null });
    }

    /** Opens WhatsApp with the reminder, then records it (owner, 2026-12-07). */
    function remind(customer: UnpaidCustomer) {
        if (!customer.reminder_url) {
            return;
        }
        window.open(customer.reminder_url, '_blank', 'noopener');
        router.post(`/payments/unpaid/${customer.uuid}/remind`, {}, { preserveScroll: true, preserveState: true });
    }

    const showReminders = filters.tab !== 'pending';

    const tabs: { key: Tab; label: string; count: number }[] = [
        { key: 'unpaid', label: 'Not paid', count: summary.unpaid_count },
        { key: 'owing', label: 'Paid part, still owing', count: summary.owing_count },
        { key: 'pending', label: 'Paid, waiting for verification', count: summary.pending_count },
    ];

    return (
        <AppLayout title="Not Paid Yet">
            <Head title={`Not Paid Yet — ${monthLabel(month)}`} />

            <div className="animate-fade-up mb-6">
                <h1 className="font-display text-2xl font-bold tracking-tight text-slate-900">Not paid yet — {monthLabel(month)}</h1>
                <p className="mt-1 text-sm text-slate-500">
                    Active customers who have paid nothing since the {monthLabel(month)} bills went out and have no prepaid months
                    or credit covering it. Updates as payments come in, so you don&apos;t have to wait for the next manuscript.
                </p>
            </div>

            <div className="animate-fade-up mb-6 grid gap-4 sm:grid-cols-3">
                <StatCard
                    label="Not paid"
                    value={String(summary.unpaid_count)}
                    hint={`${formatCurrency(summary.unpaid_total)} of monthly bills`}
                    tone="red"
                />
                <StatCard
                    label="Paid part, still owing"
                    value={String(summary.owing_count)}
                    hint={`${formatCurrency(summary.owing_total)} left to pay`}
                    tone="red"
                />
                <StatCard
                    label="Paid, waiting for verification"
                    value={String(summary.pending_count)}
                    hint={`${formatCurrency(summary.pending_total)} recorded`}
                    tone="yellow"
                />
            </div>

            <div className="animate-fade-up mb-4 rounded-lg border border-slate-200 bg-slate-50 p-4">
                <div className="flex flex-wrap items-end gap-3">
                    <div>
                        <label htmlFor="month" className="mb-1 block text-sm font-medium text-slate-700">
                            Bill month
                        </label>
                        <input
                            id="month"
                            type="month"
                            value={month}
                            max={currentMonth}
                            onChange={(e) => e.target.value && visit({ month: e.target.value })}
                            className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500"
                        />
                    </div>
                    <SelectInput
                        id="zone"
                        label="Zone"
                        value={filters.zone_uuid ?? ''}
                        onChange={(e) => visit({ zone_uuid: e.target.value || null })}
                        className="rounded-lg bg-white"
                    >
                        <option value="">All zones</option>
                        {zones.map((zone) => (
                            <option key={zone.uuid} value={zone.uuid}>
                                {zone.name}
                            </option>
                        ))}
                    </SelectInput>
                    <form onSubmit={submitSearch} className="flex items-end gap-2">
                        <TextInput
                            id="search"
                            label="Search"
                            placeholder="Name, phone or account code"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            className="rounded-lg bg-white"
                        />
                    </form>
                    {showReminders && (
                        <label className="mb-2 flex items-center gap-2 text-sm text-slate-700">
                            <input
                                type="checkbox"
                                checked={filters.not_reminded}
                                onChange={(e) => visit({ not_reminded: e.target.checked })}
                                className="rounded border-slate-300"
                            />
                            Not reminded yet
                        </label>
                    )}
                    {loading && <LoadingSpinner className="mb-2 text-slate-400" />}
                </div>
            </div>

            <div className="animate-fade-up mb-4 flex flex-wrap gap-2">
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        type="button"
                        onClick={() => visit({ tab: tab.key })}
                        className={
                            filters.tab === tab.key
                                ? 'rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white'
                                : 'rounded-lg bg-white px-4 py-2 text-sm font-semibold text-slate-700 ring-1 ring-inset ring-slate-300 hover:bg-slate-50'
                        }
                    >
                        {tab.label} ({tab.count})
                    </button>
                ))}
            </div>

            {customers.data.length === 0 ? (
                <EmptyState
                    title={
                        filters.tab === 'pending'
                            ? 'Nothing waiting for verification'
                            : filters.not_reminded
                              ? 'Everyone here has been reminded'
                              : filters.tab === 'owing'
                                ? 'Nobody paid only part of the bill'
                                : 'Everyone has paid'
                    }
                    description={
                        filters.tab === 'pending'
                            ? 'No customer in this list has a payment waiting for verification.'
                            : 'Every active customer in view has paid or is covered for this month.'
                    }
                />
            ) : (
                <Card className="animate-fade-up p-0">
                    <Table>
                        <TableHead>
                            <Th>Customer</Th>
                            <Th>Account</Th>
                            <Th>Zone</Th>
                            <Th>Phone</Th>
                            <Th>Monthly bill</Th>
                            <Th>Bill total due</Th>
                            {filters.tab === 'owing' && <Th>Paid</Th>}
                            {filters.tab === 'owing' && <Th>Still to pay</Th>}
                            {filters.tab === 'pending' ? <Th>Recorded, not verified</Th> : <Th>Last paid</Th>}
                            {showReminders && <Th>Reminder</Th>}
                            {canRecordPayment && filters.tab !== 'pending' && <Th></Th>}
                        </TableHead>
                        <TableBody>
                            {customers.data.map((customer) => (
                                <tr key={customer.uuid} className="transition-colors hover:bg-slate-50">
                                    <Td>
                                        <Link href={`/customers/${customer.uuid}`} className="font-medium text-blue-700 hover:underline">
                                            {customer.name}
                                        </Link>
                                    </Td>
                                    <Td>{customer.account_code}</Td>
                                    <Td>{customer.zone_name ?? '—'}</Td>
                                    <Td>{customer.phone ?? '—'}</Td>
                                    <Td>{formatCurrency(customer.bill)}</Td>
                                    <Td>{customer.amount_due !== null ? formatCurrency(customer.amount_due) : '—'}</Td>
                                    {filters.tab === 'owing' && <Td>{customer.paid_amount !== null ? formatCurrency(customer.paid_amount) : '—'}</Td>}
                                    {filters.tab === 'owing' && <Td className="font-semibold text-red-700">{formatCurrency(customer.owed)}</Td>}
                                    {filters.tab === 'pending' ? (
                                        <Td>{customer.pending_amount !== null ? formatCurrency(customer.pending_amount) : '—'}</Td>
                                    ) : (
                                        <Td>{customer.last_payment_date ?? 'Never'}</Td>
                                    )}
                                    {showReminders && (
                                        <Td>
                                            <ReminderCell customer={customer} canRemind={canRemind} onRemind={() => remind(customer)} />
                                        </Td>
                                    )}
                                    {canRecordPayment && filters.tab !== 'pending' && (
                                        <Td>
                                            <Link
                                                href={`/payments/create?customer=${customer.uuid}`}
                                                className="text-sm font-semibold text-blue-700 hover:underline"
                                            >
                                                Record payment
                                            </Link>
                                        </Td>
                                    )}
                                </tr>
                            ))}
                        </TableBody>
                    </Table>
                    <div className="px-4">
                        <Pagination links={customers.links} />
                    </div>
                </Card>
            )}
        </AppLayout>
    );
}

function reminderDate(at: string): string {
    return new Date(at).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
}

/** "Reminded 7 Dec by Kelvin", and the WhatsApp button (again, once reminded). */
function ReminderCell({ customer, canRemind, onRemind }: { customer: UnpaidCustomer; canRemind: boolean; onRemind: () => void }) {
    return (
        <div className="flex flex-col gap-1">
            {customer.reminded && (
                <span className="text-xs text-slate-500">
                    Reminded {reminderDate(customer.reminded.at)}
                    {customer.reminded.by ? ` by ${customer.reminded.by}` : ''}
                </span>
            )}
            {canRemind &&
                (customer.reminder_url ? (
                    <button
                        type="button"
                        onClick={onRemind}
                        className="inline-flex w-fit items-center gap-1 text-sm font-semibold text-emerald-700 hover:underline"
                    >
                        <IconBrandWhatsapp size={16} stroke={1.75} />
                        {customer.reminded ? 'Remind again' : 'Remind'}
                    </button>
                ) : (
                    <span className="text-xs text-slate-400">No WhatsApp number</span>
                ))}
            {!canRemind && !customer.reminded && <span className="text-xs text-slate-400">—</span>}
        </div>
    );
}