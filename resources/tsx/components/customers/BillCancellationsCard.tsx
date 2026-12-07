import { FormEvent, useMemo, useState } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import { IconFileX } from '@tabler/icons-react';
import { Card, CardHeader } from '@/components/ui/Card';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { Modal } from '@/components/ui/Modal';
import { SelectInput } from '@/components/ui/SelectInput';
import { TextInput } from '@/components/ui/TextInput';
import { EmptyState } from '@/components/ui/EmptyState';
import { formatMonthYear } from '@/lib/formatMonthYear';
import type { BillCancellationRow, BillCancellationStatus, CustomerBillCancellations } from '@/types';

export const BILL_CANCELLATION_STATUS: Record<BillCancellationStatus, { label: string; tone: 'slate' | 'green' | 'yellow' | 'red' | 'blue' }> = {
    pending_approval: { label: 'Awaiting approval', tone: 'yellow' },
    pending_second_approval: { label: 'Awaiting second approval', tone: 'blue' },
    approved: { label: 'Cancelled', tone: 'green' },
    rejected: { label: 'Rejected', tone: 'red' },
};

const money = (value: string | number) => `${Number(value).toLocaleString()} FCFA`;

/** `Y-m` plus one month. */
function nextMonth(period: string): string {
    const [year, month] = period.split('-').map(Number);
    const date = new Date(Date.UTC(year, month, 1));

    return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}`;
}

/**
 * Cancelling a customer's bill sent by mistake (owner, 2026-12-06): the
 * whole bill of one or more months ("bill them from January"), or part of
 * one month's bill. Someone else approves; above the arrears threshold a
 * second approver too. Once approved the bill is worked out again, shows
 * CORRECTED, and a bill already sent goes back on the list to send.
 */
export function BillCancellationsCard({ customerUuid, billCancellations }: { customerUuid: string; billCancellations: CustomerBillCancellations }) {
    const [open, setOpen] = useState(false);

    return (
        <Card className="p-0">
            <CardHeader className="border-b border-slate-100">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <span className="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-red-50 text-red-600">
                            <IconFileX size={18} stroke={1.75} />
                        </span>
                        <div>
                            <h3 className="text-base font-semibold text-slate-900">Bill cancellations</h3>
                            <p className="mt-0.5 text-xs text-slate-500">A bill sent by mistake — cancelled in full or in part, approved by someone else.</p>
                        </div>
                    </div>
                    {billCancellations.can_request && (
                        <Button type="button" variant="secondary" onClick={() => setOpen(true)}>
                            Cancel a bill
                        </Button>
                    )}
                </div>
            </CardHeader>

            {billCancellations.cancellations.length === 0 ? (
                <div className="p-4">
                    <EmptyState title="No bill cancelled" />
                </div>
            ) : (
                <ul className="divide-y divide-slate-100">
                    {billCancellations.cancellations.map((cancellation) => (
                        <BillCancellationItem key={cancellation.uuid} cancellation={cancellation} />
                    ))}
                </ul>
            )}

            {billCancellations.can_request && (
                <CancelBillModal open={open} onClose={() => setOpen(false)} customerUuid={customerUuid} options={billCancellations} />
            )}
        </Card>
    );
}

export function decideBillCancellation(uuid: string, decision: 'approve' | 'reject') {
    const reason = decision === 'reject' ? window.prompt('Why is this cancellation rejected? (optional)') : null;
    if (decision === 'reject' && reason === null) return;

    router.post(`/bill-cancellations/${uuid}/${decision}`, decision === 'reject' ? { reason } : {}, { preserveScroll: true });
}

export function BillCancellationItem({ cancellation, showCustomer = false }: { cancellation: BillCancellationRow; showCustomer?: boolean }) {
    const status = BILL_CANCELLATION_STATUS[cancellation.status];

    return (
        <li className="flex flex-col gap-3 px-5 py-4 text-sm sm:flex-row sm:items-start sm:justify-between">
            <div className="flex flex-col gap-1">
                <div className="flex flex-wrap items-center gap-2">
                    {showCustomer && cancellation.customer && (
                        <Link href={`/customers/${cancellation.customer.uuid}`} className="font-semibold text-blue-700 hover:underline">
                            {cancellation.customer.name}
                        </Link>
                    )}
                    <span className="font-semibold text-slate-900">
                        {cancellation.full ? `Whole bill, ${cancellation.months_label}` : `${money(cancellation.amount ?? 0)} off ${cancellation.months_label}`}
                    </span>
                    <Badge tone={status.tone}>{status.label}</Badge>
                </div>
                <p className="text-slate-600">
                    {money(cancellation.total)} cancelled
                    {cancellation.billed_from ? ` · billed again from ${formatMonthYear(cancellation.billed_from)}` : ''}
                </p>
                <p className="text-xs text-slate-500">
                    {cancellation.requested_by_name ? `Asked by ${cancellation.requested_by_name}` : 'Asked'}
                    {cancellation.approved_by_name ? `, approved by ${cancellation.approved_by_name}` : ''}
                    {cancellation.second_approved_by_name ? ` and ${cancellation.second_approved_by_name}` : ''}
                    {cancellation.rejected_by_name ? `, rejected by ${cancellation.rejected_by_name}` : ''}
                    {` — ${cancellation.reason}`}
                    {cancellation.rejection_reason ? ` · Rejected: ${cancellation.rejection_reason}` : ''}
                </p>
            </div>
            {cancellation.can_decide && (
                <div className="flex shrink-0 flex-wrap gap-2">
                    <Button type="button" variant="warning" onClick={() => decideBillCancellation(cancellation.uuid, 'approve')}>
                        Approve
                    </Button>
                    <Button type="button" variant="ghost" onClick={() => decideBillCancellation(cancellation.uuid, 'reject')}>
                        Reject
                    </Button>
                </div>
            )}
        </li>
    );
}

function CancelBillModal({ open, onClose, customerUuid, options }: { open: boolean; onClose: () => void; customerUuid: string; options: CustomerBillCancellations }) {
    const first = options.months[0]?.period ?? '';
    const { data, setData, post, processing, errors, reset } = useForm<{ type: 'full' | 'partial'; from_period: string; to_period: string; amount: string; reason: string }>({
        type: 'full',
        from_period: first,
        to_period: first,
        amount: '',
        reason: '',
    });

    const chargeOf = (period: string) => Number(options.months.find((month) => month.period === period)?.charge ?? 0);

    // "Bill them again from": any month after the first one cancelled, within the open months (plus the month after the last).
    const billAgainOptions = useMemo(() => {
        const after = options.months.filter((month) => month.period > data.from_period).map((month) => month.period);
        const last = options.months[options.months.length - 1]?.period;

        return last ? [...after, nextMonth(last)] : after;
    }, [options.months, data.from_period]);

    const total =
        data.type === 'partial'
            ? Math.min(Number(data.amount || 0), chargeOf(data.from_period))
            : options.months
                  .filter((month) => month.period >= data.from_period && month.period <= data.to_period)
                  .reduce((sum, month) => sum + Number(month.charge), 0);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        post(`/customers/${customerUuid}/bill-cancellations`, {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                onClose();
            },
        });
    };

    return (
        <Modal open={open} onClose={onClose} title="Cancel a bill">
            <form onSubmit={submit} className="flex flex-col gap-4">
                <p className="text-sm text-slate-600">
                    For a bill sent by mistake — e.g. the customer was told their bill starts later. Only open months; a closed month&apos;s bill is corrected with
                    an arrears adjustment. Someone else must approve it.
                </p>

                <fieldset className="flex flex-col gap-2">
                    <legend className="mb-1 text-sm font-medium text-slate-700">What to cancel</legend>
                    <label className="flex items-center gap-2 text-sm text-slate-700">
                        <input type="radio" name="type" checked={data.type === 'full'} onChange={() => setData('type', 'full')} className="h-4 w-4" />
                        The whole bill — bill them from a later month
                    </label>
                    <label className="flex items-center gap-2 text-sm text-slate-700">
                        <input type="radio" name="type" checked={data.type === 'partial'} onChange={() => setData('type', 'partial')} className="h-4 w-4" />
                        Part of one month&apos;s bill
                    </label>
                </fieldset>

                <SelectInput
                    id="cancel-from"
                    label={data.type === 'full' ? 'First month to cancel' : 'Month'}
                    value={data.from_period}
                    onChange={(e) => {
                        const from = e.target.value;
                        setData((current) => ({ ...current, from_period: from, to_period: current.to_period < from ? from : current.to_period }));
                    }}
                    error={errors.from_period}
                >
                    {options.months.map((month) => (
                        <option key={month.period} value={month.period}>
                            {month.label} — {money(month.charge)}
                            {month.generated ? '' : ' (not generated yet)'}
                        </option>
                    ))}
                </SelectInput>

                {data.type === 'full' ? (
                    <SelectInput
                        id="cancel-bill-again"
                        label="Bill them again from"
                        value={nextMonth(data.to_period)}
                        onChange={(e) => {
                            const billAgain = e.target.value;
                            // The last month cancelled is the one before.
                            const previous = [...options.months].reverse().find((month) => month.period < billAgain)?.period ?? data.from_period;
                            setData('to_period', previous);
                        }}
                        error={errors.to_period}
                    >
                        {billAgainOptions.map((period) => (
                            <option key={period} value={period}>
                                {formatMonthYear(period)}
                            </option>
                        ))}
                    </SelectInput>
                ) : (
                    <TextInput
                        id="cancel-amount"
                        label={`Amount to cancel (FCFA, up to ${money(chargeOf(data.from_period))})`}
                        type="number"
                        min="1"
                        max={chargeOf(data.from_period)}
                        required
                        value={data.amount}
                        onChange={(e) => setData('amount', e.target.value)}
                        error={errors.amount}
                    />
                )}

                <TextInput id="cancel-reason" label="Reason" required value={data.reason} onChange={(e) => setData('reason', e.target.value)} error={errors.reason} />

                <p className="rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700">
                    {money(total)} will be cancelled.{' '}
                    {total > Number(options.second_approval_above)
                        ? `Above ${money(options.second_approval_above)}: it needs a second approval.`
                        : 'One approval is enough.'}
                </p>

                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Close
                    </Button>
                    <Button type="submit" disabled={processing || total <= 0}>
                        Ask to cancel
                    </Button>
                </div>
            </form>
        </Modal>
    );
}
