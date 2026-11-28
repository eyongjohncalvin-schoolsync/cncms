import { FormEvent, useEffect, useMemo, useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import { AppLayout } from '@/layouts/AppLayout';
import { Card, CardBody, CardHeader } from '@/components/ui/Card';
import { Button } from '@/components/ui/Button';
import { TextInput } from '@/components/ui/TextInput';
import { SelectInput } from '@/components/ui/SelectInput';
import { LoadingSpinner } from '@/components/ui/LoadingSpinner';
import { InfoTip } from '@/components/ui/InfoTip';
import { VerificationBadge } from '@/components/shared/StatusBadge';
import { PaymentMethodFields } from '@/components/shared/PaymentMethodFields';
import { formatCurrency } from '@/lib/formatCurrency';
import type { Customer, CustomerRecentPayment, PaymentFrequency, PaymentMethod } from '@/types';

function frequencyLabel(freq: PaymentFrequency): string {
    return freq === 'monthly' ? 'Monthly' : freq === 'months' ? 'Multi-month' : 'Yearly';
}

interface PaymentsCreateProps {
    customers: Customer[];
    /** The signed-in user holds an open system-printed receipt book (cash controls). */
    has_receipt_book?: boolean;
    /** Prepayment offers on sale today (Settings → Prepayment offers). */
    prepayment_offers?: PrepaymentOfferOption[];
    /** Correcting a verified payment (?replaces=uuid): saving reverses it and records this one in its place. */
    replacing?: ReplacingPayment | null;
}

interface ReplacingPayment {
    uuid: string;
    customer_uuid: string;
    customer_name: string;
    amount: string;
    frequency: PaymentFrequency;
    months: number | null;
    method: PaymentMethod;
    method_reference: string | null;
    collected_at: string | null;
    /** Set when its cash was already handed in: keep the method, and no more than this. */
    handed_in_amount: string | null;
}

interface PrepaymentOfferOption {
    uuid: string;
    name: string;
    months: number;
    /** Headquarters' price… */
    price: string;
    /** …unless the customer's branch sets its own (branch uuid => price). */
    branch_prices: Record<string, string>;
}

function offerPriceFor(offer: PrepaymentOfferOption, customer: Customer | undefined): string {
    return (customer?.branch_uuid && offer.branch_prices[customer.branch_uuid]) || offer.price;
}

const frequencyOptions: { value: PaymentFrequency; label: string }[] = [
    { value: 'monthly', label: 'Monthly' },
    { value: 'months', label: 'Multi-month' },
    { value: 'yearly', label: 'Yearly' },
];

// Segmented control replacing bare native radio inputs — reuses the same
// pill-toggle look as the Single/Bulk switch above (rounded-lg bg-slate-100
// track, white "chip" for the active option) instead of unstyled browser
// radios, which were the most dated-looking control on this page.
function FrequencySelector({
    label,
    value,
    onChange,
    error,
    required,
}: {
    label: string;
    value: PaymentFrequency;
    onChange: (value: PaymentFrequency) => void;
    error?: string;
    required?: boolean;
}) {
    return (
        <div className="flex flex-col gap-1">
            <span className="text-sm font-medium text-slate-700">
                {label}
                {required && (
                    <span className="ml-0.5 text-red-500" aria-hidden="true">
                        *
                    </span>
                )}
            </span>
            <div className="inline-flex w-fit rounded-lg bg-slate-100 p-1">
                {frequencyOptions.map((option) => (
                    <button
                        key={option.value}
                        type="button"
                        aria-pressed={value === option.value}
                        onClick={() => onChange(option.value)}
                        className={`rounded-md px-3 py-1.5 text-sm font-medium transition-colors ${
                            value === option.value ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700'
                        }`}
                    >
                        {option.label}
                    </button>
                ))}
            </div>
            {error && <p className="text-xs text-red-600">{error}</p>}
        </div>
    );
}

// A `disconnected` or `suspended` customer must be reconnected
// (Customers/Show.tsx's reconnect action) before a new payment can be
// recorded against them — see App\Http\Requests\StorePaymentRequest and
// App\Services\PaymentService::createBulk(). `passive` is deliberately NOT
// filtered out here; that status stays payable. Both the single and bulk
// pickers filter these customers out entirely rather than showing them
// disabled: a disconnected/suspended customer is never a valid payment
// target from this page, so there's nothing useful for the office worker
// to do by seeing it in the list — better to keep the picker showing only
// customers they can actually record a payment for than to let them pick
// one and discover the problem via a validation error.
/** Mirrors App\Models\Payment::DUPLICATE_REASONS_PICKABLE. */
const DUPLICATE_REASONS: { value: string; label: string }[] = [
    { value: 'advance', label: 'Paying next month(s) in advance' },
    { value: 'arrears', label: 'Paying old debt' },
    { value: 'refund', label: "Customer's mistake — will be refunded" },
    { value: 'other', label: 'Other' },
];

function isPayable(customer: Customer): boolean {
    return customer.status !== 'disconnected' && customer.status !== 'suspended';
}

// Explains the isPayable() filter above to the office worker actually
// looking for a customer in the picker — otherwise a disconnected/suspended
// customer just silently isn't there, with no clue why. Links to the
// dedicated bulk-capable disconnect/suspend/reconnect workboard
// (Disconnections/Index.tsx) where the reconnect action actually lives.
function MissingCustomerNote() {
    return (
        <p className="text-xs text-slate-500">
            Don&apos;t see a customer?{' '}
            <Link href="/disconnections" className="font-medium text-blue-700 hover:underline">
                They may be disconnected or suspended — reconnect them first.
            </Link>
        </p>
    );
}

export default function PaymentsCreate({ customers, has_receipt_book = false, prepayment_offers = [], replacing = null }: PaymentsCreateProps) {
    const [mode, setMode] = useState<'single' | 'bulk'>('single');
    const payableCustomers = useMemo(() => customers.filter(isPayable), [customers]);

    return (
        <AppLayout
            title="Record Payment"
            breadcrumbs={[{ label: 'Payments', href: '/payments' }, { label: 'Record Payment' }]}
        >
            <Head title="Record Payment" />

            <div className="mb-6 flex flex-wrap items-start justify-between gap-4 animate-fade-up" style={{ animationDelay: '0ms' }}>
                <div>
                    <h2 className="font-display text-2xl text-slate-900">{replacing ? 'Correct a payment' : 'Record Payment'}</h2>
                    <p className="mt-1 text-sm text-slate-500">
                        {mode === 'single'
                            ? 'Log a customer payment and update their billing status.'
                            : 'Record standard monthly-bill payments for several customers at once.'}
                    </p>
                </div>
                <div className={`inline-flex rounded-lg bg-slate-100 p-1 ${replacing ? 'hidden' : ''}`}>
                    {(['single', 'bulk'] as const).map((option) => (
                        <button
                            key={option}
                            type="button"
                            onClick={() => setMode(option)}
                            className={`rounded-md px-3 py-1.5 text-sm font-medium transition-colors ${
                                mode === option ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700'
                            }`}
                        >
                            {option === 'single' ? 'Single' : 'Bulk'}
                        </button>
                    ))}
                </div>
            </div>

            {mode === 'single' ? (
                <SinglePaymentForm customers={payableCustomers} hasReceiptBook={has_receipt_book} offers={prepayment_offers} replacing={replacing} />
            ) : (
                <BulkPaymentForm customers={payableCustomers} />
            )}
        </AppLayout>
    );
}

function SinglePaymentForm({
    customers,
    hasReceiptBook,
    offers,
    replacing = null,
}: {
    customers: Customer[];
    hasReceiptBook: boolean;
    offers: PrepaymentOfferOption[];
    replacing?: ReplacingPayment | null;
}) {
    const [search, setSearch] = useState('');

    const { data, setData, post, processing, errors } = useForm({
        // ?customer=uuid (the "Not paid yet" list's "Record payment") picks the customer up front.
        customer_uuid: replacing?.customer_uuid ?? (typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('customer') ?? '' : ''),
        amount: replacing ? String(Math.round(Number(replacing.amount))) : '',
        credit: '',
        frequency: (replacing?.frequency ?? 'monthly') as PaymentFrequency,
        months: replacing?.months ? String(replacing.months) : '',
        // Owner's rule: a prepayment always clears arrears first (server-side too).
        clear_arrears_first: true,
        method: (replacing?.method ?? 'cash') as PaymentMethod,
        method_reference: replacing?.method_reference ?? '',
        // Correcting a verified payment: it is reversed and this one recorded in its place.
        replaces_payment_uuid: replacing?.uuid ?? '',
        replace_reason: '',
        receipt_number: '',
        // Only sent after the server says the customer already paid this
        // month (errors.duplicate) and the collector says why it's fine.
        duplicate_reason: '',
        duplicate_note: '',
        // A prepayment offer: when set, its price and months are fixed.
        prepayment_offer_uuid: '',
    });
    const selectedOffer = offers.find((offer) => offer.uuid === data.prepayment_offer_uuid);
    // Set by the server, not a form field: "already paid this month" (PaymentService::flagPossibleDuplicate()).
    const duplicateError = (errors as Record<string, string | undefined>).duplicate;

    const filteredCustomers = useMemo(() => {
        const term = search.trim().toLowerCase();

        if (!term) {
            return customers;
        }

        return customers.filter(
            (customer) => customer.name.toLowerCase().includes(term) || (customer.phone ?? '').toLowerCase().includes(term),
        );
    }, [customers, search]);

    // Recomputed only when the customer list or the selected uuid changes,
    // not on every keystroke in the search box (which re-renders this
    // component but doesn't affect which customer is selected).
    const selectedCustomer = useMemo(
        () => customers.find((customer) => customer.uuid === data.customer_uuid) ?? null,
        [customers, data.customer_uuid],
    );

    const amountBelowBill =
        selectedCustomer && data.amount !== '' && Number(data.amount) < Number(selectedCustomer.bill) && data.frequency === 'monthly';

    // Formatted once per selected-customer change and reused at both call
    // sites below, instead of re-running Intl.NumberFormat on every render.
    const formattedSelectedBill = useMemo(
        () => (selectedCustomer ? formatCurrency(selectedCustomer.bill) : null),
        [selectedCustomer],
    );

    // Selected customer's most recent payment, for the side panel's "Last
    // payment status" section. `undefined` = not yet fetched for the
    // current selection, `null` = fetched and the customer has no
    // payments yet. Fetched via a plain background fetch() rather than
    // router.visit()/Inertia — this must not navigate or reload the page
    // while the office worker is still filling in the form.
    const [lastPayment, setLastPayment] = useState<CustomerRecentPayment | null | undefined>(undefined);
    const [lastPaymentStatus, setLastPaymentStatus] = useState<'idle' | 'loading' | 'loaded' | 'error'>('idle');

    useEffect(() => {
        if (!selectedCustomer) {
            setLastPayment(undefined);
            setLastPaymentStatus('idle');
            return;
        }

        let cancelled = false;
        setLastPaymentStatus('loading');
        setLastPayment(undefined);

        fetch(`/customers/${selectedCustomer.uuid}/last-payment`, {
            headers: { Accept: 'application/json' },
        })
            .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
            .then((body: { payment: CustomerRecentPayment | null }) => {
                if (cancelled) {
                    return;
                }

                setLastPayment(body.payment);
                setLastPaymentStatus('loaded');
            })
            .catch(() => {
                if (!cancelled) {
                    setLastPaymentStatus('error');
                }
            });

        return () => {
            cancelled = true;
        };
        // Re-fetch only when the *selected customer* changes, not on every
        // keystroke elsewhere in the form.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [selectedCustomer?.uuid]);

    // Live, read-only arithmetic reference for the frequency the office
    // worker has picked — this is a GUIDE only. Per product direction, it
    // must never auto-fill `data.amount`; the office worker always types
    // the amount themselves, this just helps them double-check the math.
    const guideAmount = useMemo(() => {
        if (!selectedCustomer) {
            return null;
        }

        const bill = Number(selectedCustomer.bill);

        if (data.frequency === 'monthly') {
            return bill;
        }

        if (data.frequency === 'yearly') {
            return bill * 12;
        }

        const months = Number(data.months);

        if (!data.months || Number.isNaN(months) || months <= 0) {
            return null;
        }

        return bill * months;
    }, [selectedCustomer, data.frequency, data.months]);

    // Draw-down Q1 (references/prepayment-drawdown.md): the "clear arrears
    // first" toggle is only relevant on a months/yearly prepayment for a
    // customer who currently owes.
    const isPrepayment = data.frequency === 'months' || data.frequency === 'yearly';
    const selectedArrears = selectedCustomer ? Number(selectedCustomer.total_arrears ?? 0) : 0;
    // Debt still unpaid after anything collected since the last bill run — what an offer collects first.
    const unpaidDebt = selectedCustomer ? Number(selectedCustomer.unpaid_debt ?? 0) : 0;
    // An offer is only for a customer with no debt, so it never splits off arrears.
    const showClearArrearsToggle = isPrepayment && selectedArrears > 0 && !selectedOffer;

    // A read-only preview of how the payment splits, mirroring the mobile
    // Record Payment screen's guide. Never auto-fills anything.
    const prepaymentSplit = useMemo(() => {
        if (!showClearArrearsToggle || !selectedCustomer) {
            return null;
        }

        const rate = Number(selectedCustomer.bill);
        const amount = Number(data.amount);

        if (!Number.isFinite(rate) || rate <= 0 || !Number.isFinite(amount) || amount <= 0) {
            return null;
        }

        // Debt first, then up to the months paid for; the rest is credit.
        const cleared = Math.min(amount, selectedArrears);
        const intended = data.frequency === 'yearly' ? 12 : Number(data.months) || 0;
        const affordable = Math.floor((amount - cleared) / rate);
        const months = intended > 0 ? Math.min(intended, affordable) : affordable;
        const credit = amount - cleared - months * rate;

        return `Clears ${formatCurrency(cleared)} of debt, then covers ${months} prepaid month(s)${credit > 0 ? `; ${formatCurrency(credit)} stays as credit` : ''}.`;
    }, [showClearArrearsToggle, selectedCustomer, data.amount, data.months, data.frequency, selectedArrears]);

    function selectCustomer(uuid: string) {
        setData((current) => {
            const customer = customers.find((c) => c.uuid === uuid);

            return {
                ...current,
                customer_uuid: uuid,
                amount: customer && current.frequency === 'monthly' ? customer.bill : current.amount,
                // A confirmed repeat belongs to one customer only.
                duplicate_reason: '',
                duplicate_note: '',
                // An offer's price depends on the customer's branch: pick it again.
                prepayment_offer_uuid: '',
            };
        });
    }

    function submit(e: FormEvent) {
        e.preventDefault();
        post('/payments');
    }

    return (
        <div className="flex max-w-5xl flex-col items-start gap-6 lg:flex-row">
            <form onSubmit={submit} className="w-full animate-fade-up lg:max-w-2xl" style={{ animationDelay: '100ms' }}>
                <Card>
                    <CardHeader>
                        <h3 className="text-sm font-semibold text-slate-900">{replacing ? 'The correct payment' : 'Payment details'}</h3>
                    </CardHeader>
                    <CardBody className="flex flex-col gap-4">
                        {replacing && (
                            <div role="note" className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                                <p className="font-semibold">
                                    Correcting {replacing.customer_name}&apos;s payment of {formatCurrency(replacing.amount)}
                                    {replacing.collected_at ? ` (${new Date(replacing.collected_at).toLocaleDateString()})` : ''}.
                                </p>
                                <p className="mt-1">Saving reverses it — its receipt is voided — and records the payment below in its place.</p>
                                <p className="mt-1">
                                    {replacing.handed_in_amount
                                        ? `Its ${formatCurrency(replacing.handed_in_amount)} was already handed in`
                                        : `The collector still hands in its ${formatCurrency(replacing.amount)}`}
                                    : keep the same method, and the correct amount can&apos;t be more. If it is less, the difference goes back to the
                                    customer through a refund bon.
                                </p>
                                <div className="mt-3">
                                    <TextInput
                                        id="replace_reason"
                                        label="What was wrong?"
                                        required
                                        placeholder="e.g. Recorded on the wrong customer"
                                        value={data.replace_reason}
                                        onChange={(e) => setData('replace_reason', e.target.value)}
                                        error={errors.replace_reason}
                                    />
                                </div>
                                {(errors as Record<string, string | undefined>).money && (
                                    <p className="mt-2 text-sm text-red-600">{(errors as Record<string, string | undefined>).money}</p>
                                )}
                            </div>
                        )}
                        <div className="flex flex-col gap-1">
                            <label className="text-sm font-medium text-slate-700">
                                Customer
                                <span className="ml-0.5 text-red-500" aria-hidden="true">
                                    *
                                </span>
                            </label>
                            <TextInput
                                placeholder="Search by name or phone…"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                            />
                            <SelectInput
                                value={data.customer_uuid}
                                onChange={(e) => selectCustomer(e.target.value)}
                                error={errors.customer_uuid}
                                required
                            >
                                <option value="">Select a customer…</option>
                                {filteredCustomers.map((customer) => (
                                    <option key={customer.uuid} value={customer.uuid}>
                                        {customer.name}
                                        {customer.phone ? ` — ${customer.phone}` : ''} ({customer.zone_name})
                                    </option>
                                ))}
                            </SelectInput>
                            {selectedCustomer && (
                                <p className="text-xs text-slate-500">
                                    Monthly bill: {formattedSelectedBill} · Status: {selectedCustomer.status}
                                </p>
                            )}
                            <MissingCustomerNote />
                        </div>

                        {offers.length > 0 && selectedCustomer && (
                            // A prepayment offer fixes the amount and the months — nothing to round up by hand.
                            <div className="flex flex-col gap-1">
                                <label htmlFor="prepayment_offer_uuid" className="flex items-center gap-1 text-sm font-medium text-slate-700">
                                    Prepayment offer (optional)
                                    <InfoTip
                                        label="About prepayment offers"
                                        text="Months paid ahead at a special price. Picking one fixes the amount and the months. Only for a customer with no unpaid debt."
                                    />
                                </label>
                                <select
                                    id="prepayment_offer_uuid"
                                    value={data.prepayment_offer_uuid}
                                    onChange={(e) => {
                                        const offer = offers.find((option) => option.uuid === e.target.value);
                                        setData((current) =>
                                            offer
                                                ? {
                                                      ...current,
                                                      prepayment_offer_uuid: offer.uuid,
                                                      frequency: 'months',
                                                      months: String(offer.months),
                                                      // Old debt first, then the offer — one payment.
                                                      amount: String(Number(offerPriceFor(offer, selectedCustomer)) + unpaidDebt),
                                                      clear_arrears_first: true,
                                                  }
                                                : { ...current, prepayment_offer_uuid: '', frequency: 'monthly', months: '', amount: selectedCustomer.bill },
                                        );
                                    }}
                                    className="min-h-[40px] rounded-lg border-slate-300 text-sm focus:border-blue-500 focus:ring-blue-500"
                                >
                                    <option value="">No offer — a normal payment</option>
                                    {offers.map((offer) => (
                                        <option key={offer.uuid} value={offer.uuid}>
                                            {offer.name} — {offer.months} months for {formatCurrency(Number(offerPriceFor(offer, selectedCustomer)))}
                                        </option>
                                    ))}
                                </select>
                                {errors.prepayment_offer_uuid && <p className="text-sm text-red-600">{errors.prepayment_offer_uuid}</p>}
                                {selectedOffer && unpaidDebt > 0 && (
                                    <p className="text-xs text-amber-700">
                                        Collect {formatCurrency(Number(data.amount))}: {formatCurrency(unpaidDebt)} clears {selectedCustomer.name}&apos;s old debt,{' '}
                                        {formatCurrency(Number(offerPriceFor(selectedOffer, selectedCustomer)))} buys {selectedOffer.name}.
                                    </p>
                                )}
                            </div>
                        )}

                        <TextInput
                            id="amount"
                            label="Amount (FCFA)"
                            type="number"
                            min="0"
                            step="0.01"
                            value={data.amount}
                            onChange={(e) => setData('amount', e.target.value)}
                            error={errors.amount}
                            readOnly={Boolean(selectedOffer)}
                            hint={selectedOffer ? `Fixed by the offer: ${selectedOffer.months} months.` : undefined}
                            required
                        />
                        {amountBelowBill && (
                            <p className="-mt-3 text-xs text-yellow-600">
                                Amount is less than this customer&apos;s monthly bill ({formattedSelectedBill}).
                            </p>
                        )}

                        {!selectedOffer && (
                            <FrequencySelector
                                label="Frequency"
                                value={data.frequency}
                                onChange={(freq) => setData('frequency', freq)}
                                error={errors.frequency}
                                required
                            />
                        )}

                        {!selectedOffer && data.frequency === 'months' && (
                            <TextInput
                                id="months"
                                label="Number of months"
                                type="number"
                                min="1"
                                value={data.months}
                                onChange={(e) => setData('months', e.target.value)}
                                error={errors.months}
                                required
                            />
                        )}

                        {showClearArrearsToggle && (
                            <div className="rounded-lg border border-slate-200 bg-slate-50 p-3">
                                <p className="text-sm font-medium text-slate-700">
                                    The {formatCurrency(selectedArrears)} debt is cleared first; the rest buys prepaid months.
                                </p>
                                {prepaymentSplit && <p className="mt-1 text-xs text-slate-500">{prepaymentSplit}</p>}
                            </div>
                        )}

                        <PaymentMethodFields
                            method={data.method}
                            reference={data.method_reference}
                            onMethodChange={(method) => setData('method', method)}
                            onReferenceChange={(reference) => setData('method_reference', reference)}
                            methodError={errors.method}
                            referenceError={errors.method_reference}
                        />

                        {hasReceiptBook && (
                            <TextInput
                                id="receipt_number"
                                label="Receipt book number (if you wrote a paper receipt)"
                                placeholder="RCP-2026-000123"
                                value={data.receipt_number}
                                onChange={(e) => setData('receipt_number', e.target.value.toUpperCase())}
                                error={errors.receipt_number}
                                hint="The number printed on the leaf you gave the customer. Leave blank if you didn't use your book."
                            />
                        )}

                        <TextInput
                            id="credit"
                            label="Credit (optional)"
                            type="number"
                            min="0"
                            step="0.01"
                            value={data.credit}
                            onChange={(e) => setData('credit', e.target.value)}
                            error={errors.credit}
                        />

                        {duplicateError && (
                            // The customer already paid this month: say why another payment is fine.
                            <div role="alert" className="flex flex-col gap-3 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
                                <p className="font-semibold">{duplicateError}</p>
                                <fieldset className="flex flex-col gap-2">
                                    <legend className="mb-1 font-medium">Why is another payment fine?</legend>
                                    {DUPLICATE_REASONS.map((reason) => (
                                        <label key={reason.value} className="flex items-center gap-2">
                                            <input
                                                type="radio"
                                                name="duplicate_reason"
                                                value={reason.value}
                                                checked={data.duplicate_reason === reason.value}
                                                onChange={() => setData('duplicate_reason', reason.value)}
                                                className="h-4 w-4 border-amber-400 text-amber-600 focus:ring-amber-600"
                                            />
                                            {reason.label}
                                        </label>
                                    ))}
                                </fieldset>
                                {data.duplicate_reason === 'other' && (
                                    <TextInput
                                        id="duplicate_note"
                                        label="What happened?"
                                        value={data.duplicate_note}
                                        onChange={(e) => setData('duplicate_note', e.target.value)}
                                        error={errors.duplicate_note}
                                    />
                                )}
                                <p className="text-xs text-amber-800">It will be recorded but not verified yet — someone else in the office checks it against the first payment.</p>
                            </div>
                        )}

                        <div className="flex flex-col-reverse gap-2 border-t border-slate-200 pt-4 sm:flex-row sm:justify-end">
                            <Link href="/payments" className="w-full sm:w-auto">
                                <Button type="button" variant="secondary" className="w-full rounded-lg px-5 py-2.5 text-sm font-semibold sm:w-auto">
                                    Cancel
                                </Button>
                            </Link>
                            <Button
                                type="submit"
                                disabled={processing || (Boolean(duplicateError) && data.duplicate_reason === '')}
                                className="w-full rounded-lg px-5 py-2.5 text-sm font-semibold sm:w-auto"
                            >
                                {processing && <LoadingSpinner className="h-4 w-4" />}
                                {processing ? 'Saving…' : duplicateError ? 'Record anyway' : replacing ? 'Reverse and record the correct payment' : 'Record Payment'}
                            </Button>
                        </div>
                    </CardBody>
                </Card>
            </form>

            <div className="w-full animate-fade-up lg:sticky lg:top-6 lg:w-80 lg:flex-shrink-0" style={{ animationDelay: '150ms' }}>
                {selectedCustomer ? (
                    <div className="flex flex-col gap-4">
                        <Card>
                            <CardHeader>
                                <h3 className="text-sm font-semibold text-slate-900">Last payment status</h3>
                            </CardHeader>
                            <CardBody>
                                {lastPaymentStatus === 'loading' && (
                                    <div className="flex items-center gap-2 text-sm text-slate-500">
                                        <LoadingSpinner className="h-4 w-4" />
                                        Loading payment history…
                                    </div>
                                )}
                                {lastPaymentStatus === 'error' && (
                                    <p className="text-sm text-red-600">Couldn&apos;t load payment history. Try selecting the customer again.</p>
                                )}
                                {lastPaymentStatus === 'loaded' && lastPayment === null && (
                                    <p className="text-sm text-slate-500">No payment history yet.</p>
                                )}
                                {lastPaymentStatus === 'loaded' && lastPayment && (
                                    <dl className="flex flex-col gap-2 text-sm">
                                        <div className="flex items-center justify-between">
                                            <dt className="text-slate-500">Amount</dt>
                                            <dd className="font-medium text-slate-900">{formatCurrency(lastPayment.amount)}</dd>
                                        </div>
                                        <div className="flex items-center justify-between">
                                            <dt className="text-slate-500">Date</dt>
                                            <dd className="text-slate-700">{new Date(lastPayment.created_at).toLocaleDateString()}</dd>
                                        </div>
                                        <div className="flex items-center justify-between">
                                            <dt className="text-slate-500">Frequency</dt>
                                            <dd className="text-slate-700">{frequencyLabel(lastPayment.frequency)}</dd>
                                        </div>
                                        <div className="flex items-center justify-between">
                                            <dt className="text-slate-500">Status</dt>
                                            <dd>
                                                <VerificationBadge status={lastPayment.verification_status} />
                                            </dd>
                                        </div>
                                    </dl>
                                )}
                            </CardBody>
                        </Card>

                        <Card>
                            <CardHeader>
                                <h3 className="text-sm font-semibold text-slate-900">Frequency calculation guide</h3>
                            </CardHeader>
                            <CardBody className="flex flex-col gap-2">
                                <p className="text-xs font-medium tracking-wide text-slate-400 uppercase">Reference only — not auto-filled</p>
                                <p className="text-sm text-slate-600">
                                    Monthly bill: <span className="font-medium text-slate-900">{formattedSelectedBill}</span>
                                </p>
                                {data.frequency === 'monthly' && (
                                    <p className="text-sm text-slate-600">
                                        Suggested amount for <span className="font-medium">Monthly</span>:{' '}
                                        <span className="font-semibold text-slate-900">{formatCurrency(selectedCustomer.bill)}</span>
                                    </p>
                                )}
                                {data.frequency === 'yearly' && (
                                    <p className="text-sm text-slate-600">
                                        Suggested amount for <span className="font-medium">Yearly</span> ({formattedSelectedBill} × 12):{' '}
                                        <span className="font-semibold text-slate-900">{formatCurrency(String(guideAmount))}</span>
                                    </p>
                                )}
                                {data.frequency === 'months' &&
                                    (guideAmount !== null ? (
                                        <p className="text-sm text-slate-600">
                                            Suggested amount for <span className="font-medium">{data.months} month(s)</span> (
                                            {formattedSelectedBill} × {data.months}):{' '}
                                            <span className="font-semibold text-slate-900">{formatCurrency(String(guideAmount))}</span>
                                        </p>
                                    ) : (
                                        <p className="text-sm text-slate-500">Enter a number of months above to see a suggested amount.</p>
                                    ))}
                                <p className="mt-1 text-xs text-slate-400">
                                    This is just a guide to help you work out the amount — it won&apos;t be entered for you. Type the amount the
                                    customer actually paid into the Amount field above.
                                </p>
                            </CardBody>
                        </Card>
                    </div>
                ) : (
                    <Card>
                        <CardBody>
                            <p className="text-sm text-slate-500">Select a customer to see their payment history and a frequency guide.</p>
                        </CardBody>
                    </Card>
                )}
            </div>
        </div>
    );
}

/**
 * Records one payment per selected customer, each at that customer's own
 * bill — no per-row amount field, because the whole point is "these
 * customers each paid exactly their standard monthly bill" (see
 * App\Services\PaymentService::createBulk()). A customer needing a
 * different amount, credit, or partial payment still goes through the
 * Single form.
 */
function BulkPaymentForm({ customers }: { customers: Customer[] }) {
    const [search, setSearch] = useState('');
    const [zoneFilter, setZoneFilter] = useState('');
    const [selected, setSelected] = useState<Set<string>>(new Set());

    const { setData, transform, post, processing, errors } = useForm({
        customer_uuids: [] as string[],
        frequency: 'monthly' as PaymentFrequency,
    });

    const zones = useMemo(() => {
        const names = new Set(customers.map((customer) => customer.zone_name).filter((name): name is string => Boolean(name)));
        return [...names].sort();
    }, [customers]);

    const filteredCustomers = useMemo(() => {
        const term = search.trim().toLowerCase();

        return customers.filter((customer) => {
            if (zoneFilter && customer.zone_name !== zoneFilter) {
                return false;
            }

            if (!term) {
                return true;
            }

            return customer.name.toLowerCase().includes(term) || (customer.phone ?? '').toLowerCase().includes(term);
        });
    }, [customers, search, zoneFilter]);

    const allFilteredSelected = filteredCustomers.length > 0 && filteredCustomers.every((customer) => selected.has(customer.uuid));

    function toggle(uuid: string) {
        setSelected((current) => {
            const next = new Set(current);
            if (next.has(uuid)) {
                next.delete(uuid);
            } else {
                next.add(uuid);
            }
            return next;
        });
    }

    function toggleAllFiltered() {
        setSelected((current) => {
            const next = new Set(current);
            filteredCustomers.forEach((customer) => (allFilteredSelected ? next.delete(customer.uuid) : next.add(customer.uuid)));
            return next;
        });
    }

    const selectedCustomers = useMemo(() => customers.filter((customer) => selected.has(customer.uuid)), [customers, selected]);

    const totalAmount = useMemo(
        () => selectedCustomers.reduce((sum, customer) => sum + Number(customer.bill), 0),
        [selectedCustomers],
    );

    function submit(e: FormEvent) {
        e.preventDefault();

        const uuids = [...selected];

        // Same stale-closure hazard as Payments/Index.tsx's VerifyModal:
        // setData() alone wouldn't be guaranteed to land before post()
        // reads it, since React batches the update. transform() runs
        // synchronously right before the request body is built.
        setData('customer_uuids', uuids);
        transform((formData) => ({ ...formData, customer_uuids: uuids }));

        post('/payments/bulk', { preserveScroll: true });
    }

    return (
        <form onSubmit={submit} className="max-w-4xl animate-fade-up" style={{ animationDelay: '100ms' }}>
            <Card>
                <CardHeader>
                    <h3 className="text-sm font-semibold text-slate-900">Select customers</h3>
                </CardHeader>
                <CardBody className="flex flex-col gap-4">
                    <div className="flex flex-col gap-2 sm:flex-row">
                        <div className="sm:flex-1">
                            <TextInput placeholder="Search by name or phone…" value={search} onChange={(e) => setSearch(e.target.value)} />
                        </div>
                        <div className="sm:w-56">
                            <SelectInput value={zoneFilter} onChange={(e) => setZoneFilter(e.target.value)}>
                                <option value="">All zones</option>
                                {zones.map((zone) => (
                                    <option key={zone} value={zone}>
                                        {zone}
                                    </option>
                                ))}
                            </SelectInput>
                        </div>
                    </div>
                    <MissingCustomerNote />

                    <div className="flex items-center justify-between">
                        <label className="flex items-center gap-2 text-sm font-medium text-slate-700">
                            <input
                                type="checkbox"
                                checked={allFilteredSelected}
                                onChange={toggleAllFiltered}
                                className="h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-600"
                            />
                            Select all {filteredCustomers.length} shown
                        </label>
                        <span className="text-sm text-slate-500">{selected.size} selected</span>
                    </div>
                    {errors.customer_uuids && <p className="text-xs text-red-600">{errors.customer_uuids}</p>}

                    <div className="max-h-96 overflow-y-auto rounded-lg border border-slate-200">
                        {filteredCustomers.length === 0 ? (
                            <p className="p-4 text-center text-sm text-slate-500">No customers match this search.</p>
                        ) : (
                            <ul className="divide-y divide-slate-100">
                                {filteredCustomers.map((customer) => (
                                    <li key={customer.uuid}>
                                        <label className="flex cursor-pointer items-center justify-between gap-3 px-3 py-2 text-sm hover:bg-slate-50">
                                            <span className="flex items-center gap-3">
                                                <input
                                                    type="checkbox"
                                                    checked={selected.has(customer.uuid)}
                                                    onChange={() => toggle(customer.uuid)}
                                                    className="h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-600"
                                                />
                                                <span>
                                                    <span className="font-medium text-slate-900">{customer.name}</span>
                                                    <span className="text-slate-500"> · {customer.zone_name}</span>
                                                </span>
                                            </span>
                                            <span className="font-medium text-slate-700">{formatCurrency(customer.bill)}</span>
                                        </label>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>

                    <p className="text-xs text-slate-500">
                        Each selected customer pays one month's bill. Record a prepayment for several months on its own (Single).
                    </p>
                    {errors.frequency && <p className="text-xs text-red-600">{errors.frequency}</p>}

                    <div className="flex flex-col gap-3 border-t border-slate-200 pt-4 sm:flex-row sm:items-center sm:justify-between">
                        <p className="text-sm text-slate-600">
                            {selected.size} payment{selected.size === 1 ? '' : 's'} · total {formatCurrency(String(totalAmount))}
                        </p>
                        <div className="flex flex-col gap-2 sm:flex-row">
                            <Link href="/payments" className="w-full sm:w-auto">
                                <Button type="button" variant="secondary" className="w-full rounded-lg px-5 py-2.5 text-sm font-semibold sm:w-auto">
                                    Cancel
                                </Button>
                            </Link>
                            <Button
                                type="submit"
                                disabled={processing || selected.size === 0}
                                className="w-full rounded-lg px-5 py-2.5 text-sm font-semibold sm:w-auto"
                            >
                                {processing && <LoadingSpinner className="h-4 w-4" />}
                                {processing ? 'Saving…' : `Record ${selected.size || ''} Payments`}
                            </Button>
                        </div>
                    </div>
                </CardBody>
            </Card>
        </form>
    );
}
