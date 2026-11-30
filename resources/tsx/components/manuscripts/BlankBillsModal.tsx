import { useEffect, useState } from 'react';
import { IconDownload, IconFileDots } from '@tabler/icons-react';
import { Modal } from '@/components/ui/Modal';
import { Button } from '@/components/ui/Button';
import { SelectInput } from '@/components/ui/SelectInput';
import { TextInput } from '@/components/ui/TextInput';
import { xsrfTokenHeader } from '@/lib/csrfToken';
import { formatCurrency } from '@/lib/formatCurrency';
import type { Zone } from '@/types';

/** One logged run of blank bills (App\Services\BlankBillService::recent()). */
interface BlankBillPrint {
    uuid: string;
    period: string;
    zone_name: string | null;
    quantity: number;
    first_serial: string;
    last_serial: string;
    density: number;
    price: string | null;
    printed_by: string | null;
    printed_at: string;
}

interface BlankBillsModalProps {
    open: boolean;
    onClose: () => void;
    period: string;
    zones: Zone[];
    zoneUuid?: string | null;
}

const MAX_QUANTITY = 200;

/**
 * Blank bills (owner, 2026-11-30): bills with no customer on them, for an
 * agent who meets a real customer the system doesn't know yet. Each bill
 * gets its own BL serial and every run is logged; the PDF downloads at once.
 */
export function BlankBillsModal({ open, onClose, period, zones, zoneUuid }: BlankBillsModalProps) {
    const [month, setMonth] = useState(period);
    const [zone, setZone] = useState(zoneUuid ?? '');
    const [quantity, setQuantity] = useState('20');
    const [density, setDensity] = useState('3');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [prints, setPrints] = useState<BlankBillPrint[] | null>(null);

    function loadPrints() {
        fetch('/manuscripts/bills/blank', { headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? response.json() : { prints: [] }))
            .then((body: { prints: BlankBillPrint[] }) => setPrints(body.prints))
            .catch(() => setPrints([]));
    }

    useEffect(() => {
        if (open) {
            setMonth(period);
            setZone(zoneUuid ?? '');
            setError(null);
            loadPrints();
        }
    }, [open, period, zoneUuid]);

    async function print() {
        setBusy(true);
        setError(null);

        try {
            const response = await fetch('/manuscripts/bills/blank', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...xsrfTokenHeader() },
                body: JSON.stringify({ period: month, zone_uuid: zone || null, quantity: Number(quantity), density: Number(density) }),
            });

            if (!response.ok) {
                const body = await response.json().catch(() => ({}));
                const firstError = body.errors ? Object.values(body.errors as Record<string, string[]>)[0]?.[0] : null;
                setError(firstError ?? body.message ?? 'The blank bills could not be printed.');
                return;
            }

            const disposition = response.headers.get('Content-Disposition') ?? '';
            const name = disposition.match(/filename="([^"]+)"/)?.[1] ?? `blank-bills-${month}.pdf`;
            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download = name;
            link.click();
            URL.revokeObjectURL(url);
            loadPrints();
        } catch {
            setError('The blank bills could not be printed. Check your connection and try again.');
        } finally {
            setBusy(false);
        }
    }

    const quantityNumber = Number(quantity);
    const quantityValid = Number.isInteger(quantityNumber) && quantityNumber >= 1 && quantityNumber <= MAX_QUANTITY;

    return (
        <Modal open={open} onClose={onClose} title="Blank bills">
            <div className="space-y-4">
                <p className="text-sm text-slate-600">
                    For agents who meet a customer who isn't in the system yet. The agent writes the customer's details on the bill and
                    registers them later. Each bill has its own number (BL-…) and every print is logged below.
                </p>

                <div className="grid gap-3 sm:grid-cols-2">
                    <TextInput id="blank-month" type="month" label="Month" value={month} onChange={(event) => setMonth(event.target.value)} />
                    <SelectInput id="blank-zone" label="Zone" value={zone} onChange={(event) => setZone(event.target.value)}>
                        <option value="">No zone (agent writes it)</option>
                        {zones.map((item) => (
                            <option key={item.uuid} value={item.uuid}>
                                {item.name}
                            </option>
                        ))}
                    </SelectInput>
                    <TextInput
                        id="blank-quantity"
                        type="number"
                        min={1}
                        max={MAX_QUANTITY}
                        label="How many bills"
                        value={quantity}
                        onChange={(event) => setQuantity(event.target.value)}
                        error={quantity !== '' && !quantityValid ? `Between 1 and ${MAX_QUANTITY}.` : undefined}
                    />
                    <SelectInput id="blank-density" label="Bills per A4 page" value={density} onChange={(event) => setDensity(event.target.value)}>
                        <option value="2">2 per page</option>
                        <option value="3">3 per page</option>
                        <option value="4">4 per page</option>
                    </SelectInput>
                </div>

                <p className="text-xs text-slate-500">
                    The standard monthly price is printed. Arrears, credit and total are left blank. Payment is valid only with an official
                    receipt.
                </p>

                {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}

                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose}>
                        Close
                    </Button>
                    <Button type="button" onClick={print} disabled={busy || !quantityValid || month === ''}>
                        <IconFileDots size={16} stroke={1.75} />
                        {busy ? 'Preparing…' : 'Download blank bills'}
                    </Button>
                </div>

                <div className="border-t border-slate-200 pt-3">
                    <h3 className="text-sm font-semibold text-slate-800">Recent prints</h3>
                    {prints === null ? (
                        <p className="mt-2 text-xs text-slate-500">Loading…</p>
                    ) : prints.length === 0 ? (
                        <p className="mt-2 text-xs text-slate-500">No blank bills printed yet.</p>
                    ) : (
                        <ul className="mt-2 divide-y divide-slate-100">
                            {prints.map((item) => (
                                <li key={item.uuid} className="flex items-center justify-between gap-3 py-2 text-xs">
                                    <span className="min-w-0">
                                        <span className="block font-medium text-slate-800">
                                            {item.quantity} bills · {item.first_serial} → {item.last_serial}
                                        </span>
                                        <span className="block text-slate-500">
                                            {item.period}
                                            {item.zone_name ? ` · ${item.zone_name}` : ''}
                                            {item.price ? ` · ${formatCurrency(Number(item.price))}` : ''} · {item.printed_by ?? 'Unknown'},{' '}
                                            {new Date(item.printed_at).toLocaleString()}
                                        </span>
                                    </span>
                                    <a
                                        href={`/manuscripts/bills/blank/${item.uuid}`}
                                        className="inline-flex shrink-0 items-center gap-1 font-medium text-blue-600 hover:underline"
                                    >
                                        <IconDownload size={14} stroke={1.75} />
                                        Again
                                    </a>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>
        </Modal>
    );
}
