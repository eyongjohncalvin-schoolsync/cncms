import { Head, router } from '@inertiajs/react';
import { IconFileX } from '@tabler/icons-react';
import { AppLayout } from '@/layouts/AppLayout';
import { Card } from '@/components/ui/Card';
import { StatCard } from '@/components/ui/StatCard';
import { Pagination } from '@/components/ui/Pagination';
import { EmptyState } from '@/components/ui/EmptyState';
import { BillCancellationItem } from '@/components/customers/BillCancellationsCard';
import type { BillCancellationRow, PaginationLink } from '@/types';

type Status = 'open' | 'approved' | 'rejected' | 'all';

interface Props {
    status: Status;
    cancellations: { data: BillCancellationRow[]; links: PaginationLink[] };
    month: { label: string; cancelled: string; bills: number };
    second_approval_above: string;
}

const tabs: { key: Status; label: string }[] = [
    { key: 'open', label: 'Awaiting approval' },
    { key: 'approved', label: 'Cancelled' },
    { key: 'rejected', label: 'Rejected' },
    { key: 'all', label: 'All' },
];

/**
 * Bill cancellations (owner, 2026-12-06): bills sent by mistake, cancelled
 * in full or in part. What waits for a decision, the rest, and what came
 * off this month's bills. Asked for on the customer page.
 */
export default function BillCancellationsIndex({ status, cancellations, month, second_approval_above }: Props) {
    return (
        <AppLayout title="Bill cancellations">
            <Head title="Bill cancellations" />

            <div className="animate-fade-up mb-4 flex items-center gap-3">
                <span className="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-red-100 text-red-700">
                    <IconFileX size={20} stroke={1.75} />
                </span>
                <div>
                    <h1 className="font-display text-2xl text-slate-900">Bill cancellations</h1>
                    <p className="text-sm text-slate-500">
                        Bills sent by mistake, cancelled in full or in part. Above {Number(second_approval_above).toLocaleString()} FCFA a second approver is
                        needed. Ask from the customer&apos;s page.
                    </p>
                </div>
            </div>

            <div className="animate-fade-up mb-4 grid gap-4 sm:grid-cols-2" style={{ animationDelay: '20ms' }}>
                <StatCard label={`Cancelled off ${month.label} bills`} value={`${Number(month.cancelled).toLocaleString()} FCFA`} />
                <StatCard label={`${month.label} bills corrected`} value={String(month.bills)} />
            </div>

            <div className="animate-fade-up mb-4 flex gap-1 overflow-x-auto border-b border-slate-200" style={{ animationDelay: '40ms' }}>
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        type="button"
                        onClick={() => router.get('/bill-cancellations', { status: tab.key }, { preserveScroll: true })}
                        className={`-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium transition-colors ${
                            status === tab.key ? 'border-red-600 text-red-700' : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-700'
                        }`}
                    >
                        {tab.label}
                    </button>
                ))}
            </div>

            <Card className="p-0">
                {cancellations.data.length === 0 ? (
                    <div className="p-4">
                        <EmptyState title={status === 'open' ? 'Nothing waits for approval' : 'No bill cancellations'} />
                    </div>
                ) : (
                    <ul className="divide-y divide-slate-100">
                        {cancellations.data.map((cancellation) => (
                            <BillCancellationItem key={cancellation.uuid} cancellation={cancellation} showCustomer />
                        ))}
                    </ul>
                )}
            </Card>

            <div className="mt-4">
                <Pagination links={cancellations.links} />
            </div>
        </AppLayout>
    );
}
