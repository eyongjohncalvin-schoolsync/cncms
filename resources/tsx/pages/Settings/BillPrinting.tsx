import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import { TextInput } from '@/components/ui/TextInput';
import { IconPrinter, IconCheck, IconAlertCircle, IconExternalLink, IconFileText } from '@tabler/icons-react';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsTabs } from '@/components/settings/SettingsTabs';
import { Button } from '@/components/ui/Button';
import { Card, CardBody, CardHeader } from '@/components/ui/Card';
import { LoadingSpinner } from '@/components/ui/LoadingSpinner';

type BillTemplate = 'classic' | 'compact' | 'modern';

interface SettingsBillPrintingProps {
    bill_template: BillTemplate;
    bills_per_page: number;
    templates: BillTemplate[];
    bills_per_page_options: number[];
    branding: BillBrandingSettings;
}

type Watermark = 'off' | 'very_light' | 'light';

/** Bill messages and branding (owner, 2026-11-30 — App\Support\BillBranding). */
interface BillBrandingSettings {
    note_receipt: boolean;
    note_momo: boolean;
    note_custom: string | null;
    note_max: number;
    color_primary: string | null;
    color_accent: string | null;
    logo_colors: { primary: string; accent: string };
    has_logo: boolean;
    watermark: Watermark;
    watermarks: Watermark[];
    has_momo: boolean;
    support: string | null;
}

type FormErrors = Record<string, string | undefined>;

const WATERMARK_LABELS: Record<Watermark, string> = {
    off: 'Off',
    very_light: 'Very light',
    light: 'Light',
};

function FieldError({ message }: { message?: string }) {
    if (!message) {
        return null;
    }

    return (
        <p className="mt-2 flex items-center gap-1 text-xs text-red-600">
            <IconAlertCircle size={14} />
            {message}
        </p>
    );
}

/** A switch posted as 0/1: the hidden 0 is sent when the box is unticked. */
function Toggle({ name, label, hint, defaultChecked }: { name: string; label: string; hint: string; defaultChecked: boolean }) {
    return (
        <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-4 hover:border-slate-300">
            <input type="hidden" name={name} value="0" />
            <input
                type="checkbox"
                name={name}
                value="1"
                defaultChecked={defaultChecked}
                className="mt-0.5 h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-600"
            />
            <span>
                <span className="block text-sm font-medium text-slate-900">{label}</span>
                <span className="mt-0.5 block text-xs text-slate-500">{hint}</span>
            </span>
        </label>
    );
}

function BillMessagesCard({ branding, errors }: { branding: BillBrandingSettings; errors: FormErrors }) {
    const [custom, setCustom] = useState(branding.note_custom ?? '');

    return (
        <Card className="animate-fade-up">
            <CardHeader className="border-b border-slate-100">
                <h2 className="text-base font-semibold text-slate-900">Bill Messages</h2>
                <p className="mt-0.5 text-xs text-slate-500">Short lines printed on every bill. Kept short so they fit even 3 bills per page.</p>
            </CardHeader>
            <CardBody className="space-y-4 p-6">
                <div className="grid gap-4 md:grid-cols-2">
                    <Toggle
                        name="bill_note_receipt"
                        label="Receipt warning"
                        hint="“Never pay without an official receipt.”"
                        defaultChecked={branding.note_receipt}
                    />
                    <Toggle
                        name="bill_note_momo"
                        label="Mobile Money warning"
                        hint={
                            branding.has_momo
                                ? '“Send MoMo only to the number on this bill.”'
                                : 'Add a MoMo number in Company Info first — the warning prints only with one.'
                        }
                        defaultChecked={branding.note_momo}
                    />
                </div>
                <div>
                    <TextInput
                        id="bill_note_custom"
                        name="bill_note_custom"
                        label="Your message (optional)"
                        placeholder="e.g. Merry Christmas and a happy new year from all of us!"
                        maxLength={branding.note_max}
                        value={custom}
                        onChange={(event) => setCustom(event.target.value)}
                        error={errors.bill_note_custom}
                        hint={`${custom.length}/${branding.note_max} characters — clear it to print nothing.`}
                    />
                </div>
                <p className="text-xs text-slate-500">
                    {branding.support ? (
                        <>
                            Every bill also shows your complaints / support number, <span className="font-medium text-slate-700">{branding.support}</span>.
                        </>
                    ) : (
                        <>No support number is set — add one in Company Info so customers know where to call with complaints.</>
                    )}
                </p>
            </CardBody>
        </Card>
    );
}

function BillLookCard({ branding, errors }: { branding: BillBrandingSettings; errors: FormErrors }) {
    const [useLogoColors, setUseLogoColors] = useState(branding.color_primary === null && branding.color_accent === null);
    const [primary, setPrimary] = useState(branding.color_primary ?? branding.logo_colors.primary);
    const [accent, setAccent] = useState(branding.color_accent ?? branding.logo_colors.accent);

    return (
        <Card className="animate-fade-up">
            <CardHeader className="border-b border-slate-100">
                <h2 className="text-base font-semibold text-slate-900">Colours &amp; Watermark</h2>
                <p className="mt-0.5 text-xs text-slate-500">
                    Used by the coloured bill (2 or 3 per page) and Signal Modern. Classic and Kumba Compact stay black-and-white for cheap
                    printing; all of them carry the watermark.
                </p>
            </CardHeader>
            <CardBody className="space-y-5 p-6">
                <label className="flex cursor-pointer items-start gap-3">
                    <input
                        type="checkbox"
                        checked={useLogoColors}
                        onChange={(event) => setUseLogoColors(event.target.checked)}
                        className="mt-0.5 h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-600"
                    />
                    <span>
                        <span className="block text-sm font-medium text-slate-900">Use the colours of my logo</span>
                        <span className="mt-0.5 block text-xs text-slate-500">
                            {branding.has_logo
                                ? 'Picked from your logo automatically. Untick to choose your own.'
                                : 'No logo uploaded yet — the bill uses the default blue until you add one in Company Info.'}
                        </span>
                    </span>
                </label>

                {useLogoColors ? (
                    <>
                        <input type="hidden" name="bill_color_primary" value="" />
                        <input type="hidden" name="bill_color_accent" value="" />
                        <div className="flex flex-wrap gap-4">
                            <Swatch label="Main colour" colour={branding.logo_colors.primary} />
                            <Swatch label="Accent" colour={branding.logo_colors.accent} />
                        </div>
                    </>
                ) : (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <ColourField name="bill_color_primary" label="Main colour" hint="Headings and the TOTAL bar" value={primary} onChange={setPrimary} error={errors.bill_color_primary} />
                        <ColourField name="bill_color_accent" label="Accent" hint="Top stripe, BILL label and the MoMo box" value={accent} onChange={setAccent} error={errors.bill_color_accent} />
                    </div>
                )}
                <p className="text-xs text-slate-500">Colours that are too light to read are darkened automatically when printing.</p>

                <div>
                    <p className="text-sm font-medium text-slate-900">Logo watermark</p>
                    <p className="mt-0.5 text-xs text-slate-500">Your logo, faded across the middle of each bill. Makes photocopied fake bills easier to spot.</p>
                    <div className="mt-3 flex flex-wrap gap-3">
                        {branding.watermarks.map((option) => (
                            <label
                                key={option}
                                className="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-4 py-2 text-sm hover:border-slate-300 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/50"
                            >
                                <input
                                    type="radio"
                                    name="bill_watermark"
                                    value={option}
                                    defaultChecked={branding.watermark === option}
                                    className="h-4 w-4 border-slate-300 text-blue-600 focus:ring-blue-600"
                                />
                                {WATERMARK_LABELS[option]}
                            </label>
                        ))}
                    </div>
                    {!branding.has_logo && <p className="mt-2 text-xs text-amber-700">The watermark appears once a logo (PNG, JPG or WEBP) is uploaded.</p>}
                    <FieldError message={errors.bill_watermark} />
                </div>

                <p className="text-xs text-slate-500">Save, then open a Preview above to see the result as a real PDF.</p>
            </CardBody>
        </Card>
    );
}

function Swatch({ label, colour }: { label: string; colour: string }) {
    return (
        <span className="flex items-center gap-2 text-sm text-slate-700">
            <span className="h-8 w-8 rounded-lg ring-1 ring-slate-200" style={{ backgroundColor: colour }} />
            <span>
                <span className="block font-medium">{label}</span>
                <span className="block font-mono text-xs text-slate-500">{colour}</span>
            </span>
        </span>
    );
}

function ColourField({
    name,
    label,
    hint,
    value,
    onChange,
    error,
}: {
    name: string;
    label: string;
    hint: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
}) {
    return (
        <div>
            <label htmlFor={name} className="text-sm font-medium text-slate-700">
                {label}
            </label>
            <div className="mt-1.5 flex items-center gap-3">
                <input
                    id={name}
                    type="color"
                    name={name}
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                    className="h-10 w-14 cursor-pointer rounded-lg border border-slate-200 bg-white p-1"
                />
                <span className="font-mono text-xs text-slate-500">{value}</span>
            </div>
            <p className="mt-1 text-xs text-slate-500">{hint}</p>
            <FieldError message={error} />
        </div>
    );
}

const TEMPLATE_META: Record<BillTemplate, { name: string; description: string }> = {
    classic: {
        name: 'Classic Ledger',
        description:
            'Formal ruled letterhead, boxed account details, an amount-in-words line, and a signature/tear-off stub for the delivering collector.',
    },
    compact: {
        name: 'Kumba Compact',
        description:
            'Condensed receipt style with the amount due reversed out white-on-black — survives weak toner and photocopying. Used automatically for every cell whenever Bills Per Page is set above 1.',
    },
    modern: {
        name: 'Signal Modern',
        description:
            'Full A4 layout with a branded accent band, a large amount-due panel, and payment methods shown as labeled chips.',
    },
};

/**
 * A tiny static thumbnail (not a rendered PDF — see the design review this
 * cycle) showing how N bills tile onto one physical sheet. The per-TEMPLATE
 * preview below is the real PDF; this density picker only needs a simple
 * visual icon since density always uses the 'compact' template regardless
 * of which one is selected above (resources/views/pdf/bills/_grid.blade.php).
 */
function DensityDiagram({ density }: { density: number }) {
    const cellClass = 'rounded-sm border border-slate-400 bg-slate-100';

    if (density === 1) {
        return (
            <div className="flex h-16 w-12 items-center justify-center">
                <div className={`${cellClass} h-16 w-12`} />
            </div>
        );
    }

    if (density === 2 || density === 3) {
        return (
            <div className="flex h-16 w-12 flex-col gap-1">
                {Array.from({ length: density }, (_, i) => (
                    <div key={i} className={`${cellClass} flex-1`} />
                ))}
            </div>
        );
    }

    return (
        <div className="grid h-16 w-12 grid-cols-2 gap-1">
            <div className={cellClass} />
            <div className={cellClass} />
            <div className={cellClass} />
            <div className={cellClass} />
        </div>
    );
}

export default function SettingsBillPrinting({
    bill_template,
    bills_per_page,
    templates,
    bills_per_page_options,
    branding,
}: SettingsBillPrintingProps) {
    return (
        <AppLayout
            title="Bill Printing"
            breadcrumbs={[{ label: 'Settings', href: '/settings/company' }, { label: 'Bill Printing' }]}
        >
            <Head title="Settings — Bill Printing" />

            <SettingsTabs active="bill-printing" />

            <div className="mb-8 flex items-center gap-4">
                <span className="inline-flex h-14 w-14 items-center justify-center rounded-2xl bg-linear-to-br from-blue-500 to-blue-600 text-white shadow-lg shadow-blue-500/25">
                    <IconPrinter size={24} stroke={1.75} />
                </span>
                <div>
                    <h1 className="font-display text-3xl font-semibold tracking-tight text-slate-900">Bill Printing</h1>
                    <p className="mt-1 text-sm text-slate-500">
                        Choose the bill layout and how many bills print per sheet. Preview each layout as a real PDF
                        before saving.
                    </p>
                </div>
            </div>

            <div className="max-w-4xl">
                <Form action="/settings/bill-printing" method="patch">
                    {({ errors, processing, recentlySuccessful }) => (
                        <div className="space-y-6">
                            <Card className="animate-fade-up">
                                <CardHeader className="border-b border-slate-100">
                                    <h2 className="text-base font-semibold text-slate-900">Bill Template</h2>
                                    <p className="mt-0.5 text-xs text-slate-500">
                                        Applies to every single-customer bill printed from a customer's page, and to
                                        bulk-printed sheets set to one bill per page.
                                    </p>
                                </CardHeader>
                                <CardBody className="p-6">
                                    <div className="grid gap-4 md:grid-cols-3">
                                        {templates.map((template) => {
                                            const meta = TEMPLATE_META[template];

                                            return (
                                                <label
                                                    key={template}
                                                    className="flex cursor-pointer flex-col gap-3 rounded-xl border border-slate-200 p-4 hover:border-slate-300 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/50 has-[:checked]:ring-1 has-[:checked]:ring-blue-500"
                                                >
                                                    <div className="flex items-start justify-between gap-2">
                                                        <span className="flex items-center gap-2 text-sm font-semibold text-slate-900">
                                                            <input
                                                                type="radio"
                                                                name="bill_template"
                                                                value={template}
                                                                defaultChecked={bill_template === template}
                                                                className="h-4 w-4 border-slate-300 text-blue-600 focus:ring-blue-600"
                                                            />
                                                            {meta.name}
                                                        </span>
                                                    </div>
                                                    <p className="text-xs leading-relaxed text-slate-500">{meta.description}</p>
                                                    {/*
                                                        A real dompdf-rendered PDF, not an HTML mockup — dompdf's CSS
                                                        rendering has real quirks an HTML approximation wouldn't
                                                        faithfully represent, and the whole point of a preview is
                                                        seeing what will actually print. Opens in a new tab rather
                                                        than an inline <iframe> — PDF-in-iframe rendering is
                                                        inconsistent across browsers/devices (some prompt a download
                                                        instead of rendering inline), while a plain link to the same
                                                        URL works everywhere.
                                                    */}
                                                    <a
                                                        href={`/settings/bill-printing/preview/${template}`}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="mt-auto inline-flex items-center gap-1.5 text-xs font-medium text-blue-600 hover:text-blue-700"
                                                    >
                                                        <IconFileText size={14} stroke={1.75} />
                                                        View live preview (PDF)
                                                        <IconExternalLink size={12} stroke={1.75} />
                                                    </a>
                                                </label>
                                            );
                                        })}
                                    </div>
                                    {errors.bill_template && (
                                        <p className="mt-3 flex items-center gap-1 text-xs text-red-600">
                                            <IconAlertCircle size={14} />
                                            {errors.bill_template}
                                        </p>
                                    )}
                                </CardBody>
                            </Card>

                            <Card className="animate-fade-up">
                                <CardHeader className="border-b border-slate-100">
                                    <h2 className="text-base font-semibold text-slate-900">Bills Per Page</h2>
                                    <p className="mt-0.5 text-xs text-slate-500">
                                        For bulk printing runs. 2 and 3 per page use the coloured card; 4 per page uses
                                        the black-and-white Kumba Compact layout, whatever template is selected above.
                                    </p>
                                </CardHeader>
                                <CardBody className="p-6">
                                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                        {bills_per_page_options.map((option) => (
                                            <label
                                                key={option}
                                                className="flex cursor-pointer items-center gap-4 rounded-xl border border-slate-200 p-4 hover:border-slate-300 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/50 has-[:checked]:ring-1 has-[:checked]:ring-blue-500"
                                            >
                                                <input
                                                    type="radio"
                                                    name="bills_per_page"
                                                    value={option}
                                                    defaultChecked={bills_per_page === option}
                                                    className="h-4 w-4 border-slate-300 text-blue-600 focus:ring-blue-600"
                                                />
                                                <DensityDiagram density={option} />
                                                <span className="flex flex-col gap-1">
                                                    <span className="text-sm font-medium text-slate-900">
                                                        {option} {option === 1 ? 'bill' : 'bills'} / page
                                                    </span>
                                                    {option > 1 && (
                                                        <a
                                                            href={`/settings/bill-printing/preview-sheet/${option}`}
                                                            target="_blank"
                                                            rel="noreferrer"
                                                            className="inline-flex items-center gap-1 text-xs font-medium text-blue-600 hover:text-blue-700"
                                                        >
                                                            Preview
                                                            <IconExternalLink size={12} stroke={1.75} />
                                                        </a>
                                                    )}
                                                </span>
                                            </label>
                                        ))}
                                    </div>
                                    {errors.bills_per_page && (
                                        <p className="mt-3 flex items-center gap-1 text-xs text-red-600">
                                            <IconAlertCircle size={14} />
                                            {errors.bills_per_page}
                                        </p>
                                    )}
                                </CardBody>
                            </Card>

                            <BillMessagesCard branding={branding} errors={errors} />
                            <BillLookCard branding={branding} errors={errors} />

                            <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    {recentlySuccessful && (
                                        <span className="flex items-center gap-1.5 text-sm font-medium text-emerald-600 animate-fade-up">
                                            <IconCheck size={16} />
                                            Changes saved successfully
                                        </span>
                                    )}
                                </div>
                                <Button
                                    type="submit"
                                    disabled={processing}
                                    className="w-full rounded-xl bg-slate-900 px-6 py-2.5 text-sm font-semibold text-white shadow-lg shadow-slate-900/10 hover:bg-slate-800 sm:w-auto"
                                >
                                    {processing && <LoadingSpinner className="mr-2 text-white" />}
                                    {processing ? 'Saving…' : 'Save Changes'}
                                </Button>
                            </div>
                        </div>
                    )}
                </Form>
            </div>
        </AppLayout>
    );
}
