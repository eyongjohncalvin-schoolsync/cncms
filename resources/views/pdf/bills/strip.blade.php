{{--
    "Strip" — the owner-approved card for 2 and 3 bills per A4 sheet
    (pdf/bills/_grid.blade.php forces it for density 2 and 3). A navy/blue
    top rule, logo + issuer letterhead with a BILL pill and the period, a
    tinted Bill No / Issued / Pay before strip, a ruled customer table, the
    three money lines, a reversed-out TOTAL AMOUNT DUE bar with the amount
    in words, and a MOMO box beside the disconnection notice. No signature
    lines — a bill is not signed.

    $strip_size is 'half' (2-up) or 'third' (3-up); only font sizes and
    paddings change between them. Expects the same variables as
    classic.blade.php. Self-contained fragment scoped under .bill-strip.
--}}
@php
    $stripSize = ($strip_size ?? 'half') === 'third' ? 'third' : 'half';
    $fine = number_format((float) ($company?->reconnection_fine ?? 0), 2);
    // Blank bill (App\Services\BlankBillService): customer and money lines
    // are left empty for the agent's pen; only the standard price prints.
    $blank = ! empty($is_blank);
    $writeIn = '.................................';
    // Colours, watermark, messages and support number (App\Support\BillBranding).
    $brand = $branding ?? \App\Support\BillBranding::for($company);
    $notes = $brand['notes'];
    // A blank bill always says it: no receipt, no payment.
    if ($blank && ! in_array('Never pay without an official receipt.', $notes, true)) {
        array_unshift($notes, 'Payment is valid only with an official receipt.');
    }
@endphp
<style>
    .bill-strip {
        font-family: 'DejaVu Sans', sans-serif;
        color: #1f2937;
        border: 1px solid #c9d6e8;
        border-radius: 8px;
        background: #fff;
    }
    .bill-strip .bs-rule-navy { height: 5px; background: {{ $brand['primary'] }}; border-top-left-radius: 8px; border-top-right-radius: 8px; }
    .bill-strip .bs-rule-blue { height: 3px; background: {{ $brand['accent'] }}; }
    .bill-strip .bs-body { padding: 0 14px 10px 14px; }
    .bill-strip table { width: 100%; border-collapse: collapse; }
    .bill-strip td { vertical-align: middle; }
    .bill-strip .bs-sample-flag { text-align: center; font-weight: bold; color: #b91c1c; border: 1px dashed #b91c1c; padding: 2px; margin-top: 4px; font-size: 8px; }
    .bill-strip .bs-name { font-weight: bold; color: {{ $brand['primary'] }}; }
    .bill-strip .bs-sub { color: #4b5563; }
    .bill-strip .bs-pill { display: inline-block; background: {{ $brand['accent'] }}; color: #fff; font-weight: bold; letter-spacing: 1px; border-radius: 3px; }
    .bill-strip .bs-period { font-weight: bold; color: {{ $brand['primary'] }}; }
    .bill-strip .bs-meta { background: {{ $brand['tint'] }}; border-radius: 4px; color: #4b5563; }
    .bill-strip .bs-meta b { color: {{ $brand['primary'] }}; }
    .bill-strip .bs-meta .bs-deadline { color: #c0392b; }
    .bill-strip table.bs-fields td { border-bottom: 1px solid #dbe3ee; }
    .bill-strip table.bs-fields td.bs-label { color: #4b5563; }
    .bill-strip table.bs-money td.bs-val { text-align: right; font-family: 'DejaVu Sans Mono', monospace; }
    .bill-strip table.bs-money tr.bs-shade td { background: {{ $brand['soft'] }}; }
    .bill-strip table.bs-money tr.bs-extra td { color: #7c2d12; }
    .bill-strip .bs-total { background: {{ $brand['primary'] }}; color: #fff; border-left: 6px solid {{ $brand['accent'] }}; }
    .bill-strip .bs-total-label { font-weight: bold; }
    .bill-strip .bs-total-words { font-style: italic; color: {{ $brand['muted_on_primary'] }}; }
    .bill-strip .bs-total-val { text-align: right; font-weight: bold; font-family: 'DejaVu Sans Mono', monospace; }
    .bill-strip .bs-total-val span { color: {{ $brand['muted_on_primary'] }}; }
    .bill-strip .bs-momo { border: 1.5px solid {{ $brand['accent'] }}; }
    .bill-strip .bs-momo-label { color: {{ $brand['accent'] }}; font-weight: bold; letter-spacing: 0.5px; }
    .bill-strip .bs-momo-value { color: {{ $brand['primary'] }}; font-weight: bold; }
    .bill-strip .bs-notice { color: #4b5563; }
    .bill-strip .bs-notice b { color: #c0392b; }
    .bill-strip .bs-blank-flag { color: #7c2d12; font-weight: bold; }
    .bill-strip .bs-write { color: #94a3b8; }
    .bs-half table.bs-fields.bs-handwrite td { padding-top: 9px; padding-bottom: 9px; }
    .bs-third table.bs-fields.bs-handwrite td { padding-top: 4px; padding-bottom: 4px; }

    /* 2 per A4 */
    .bs-half .bs-logo { max-height: 44px; max-width: 110px; }
    .bs-half .bs-head td { padding-top: 12px; }
    .bs-half .bs-name { font-size: 15px; }
    .bs-half .bs-sub { font-size: 10px; }
    .bs-half .bs-pill { font-size: 9px; padding: 2px 8px; }
    .bs-half .bs-period { font-size: 14px; }
    .bs-half .bs-meta { font-size: 9px; margin-top: 10px; }
    .bs-half .bs-meta td { padding: 5px 10px; }
    .bs-half table.bs-fields { margin-top: 6px; }
    .bs-half table.bs-fields td { font-size: 11px; padding: 5px 8px; }
    .bs-half table.bs-money { margin-top: 8px; }
    .bs-half table.bs-money td { font-size: 11px; padding: 4px 8px; }
    .bs-half .bs-total { margin-top: 8px; }
    .bs-half .bs-total td { padding: 7px 12px; }
    .bs-half .bs-total-label { font-size: 14px; }
    .bs-half .bs-total-words { font-size: 9px; }
    .bs-half .bs-total-val { font-size: 19px; }
    .bs-half .bs-total-val span { font-size: 11px; }
    .bs-half .bs-bottom { margin-top: 8px; }
    .bs-half .bs-momo { padding: 5px 8px; }
    .bs-half .bs-momo-label { font-size: 8px; }
    .bs-half .bs-momo-value { font-size: 11px; }
    .bs-half .bs-notice { font-size: 8.5px; padding-left: 10px; }

    /* 3 per A4 */
    .bs-third .bs-logo { max-height: 30px; max-width: 80px; }
    .bs-third .bs-head td { padding-top: 5px; }
    .bs-third .bs-name { font-size: 12.5px; }
    .bs-third .bs-sub { font-size: 8px; }
    .bs-third .bs-pill { font-size: 7.5px; padding: 1px 6px; }
    .bs-third .bs-period { font-size: 12px; }
    .bs-third .bs-meta { font-size: 7.5px; margin-top: 3px; }
    .bs-third .bs-meta td { padding: 3px 8px; }
    .bs-third table.bs-fields { margin-top: 2px; }
    .bs-third table.bs-fields td { font-size: 8.5px; padding: 1.5px 8px; }
    .bs-third table.bs-money { margin-top: 4px; }
    .bs-third table.bs-money td { font-size: 8.5px; padding: 1.5px 8px; }
    .bs-third .bs-total { margin-top: 4px; }
    .bs-third .bs-total td { padding: 3px 10px; }
    .bs-third .bs-total-label { font-size: 11.5px; }
    .bs-third .bs-total-words { font-size: 7.5px; }
    .bs-third .bs-total-val { font-size: 15px; }
    .bs-third .bs-total-val span { font-size: 9px; }
    .bs-third .bs-bottom { margin-top: 5px; }
    .bs-third .bs-momo { padding: 3px 7px; }
    .bs-third .bs-momo-label { font-size: 7px; }
    .bs-third .bs-momo-value { font-size: 9px; }
    .bs-third .bs-notice { font-size: 7px; padding-left: 8px; }

    /* Messages, support number and the logo watermark (owner, 2026-11-30). */
    .bill-strip { position: relative; }
    .bill-strip .bs-notes { color: #b91c1c; font-weight: bold; }
    .bill-strip .bs-custom { color: {{ $brand['primary'] }}; font-style: italic; font-weight: bold; }
    .bill-strip .bs-watermark { position: absolute; left: 50%; }
    .bs-half .bs-watermark { width: 70mm; margin-left: -35mm; top: 28mm; }
    .bs-third .bs-watermark { width: 50mm; margin-left: -25mm; top: 16mm; }
    .bs-half .bs-support-label { margin-top: 4px; }
    .bs-third .bs-support-label { margin-top: 2px; }
    .bs-half .bs-notes, .bs-half .bs-custom { margin-bottom: 2px; }
    .bs-third .bs-notes, .bs-third .bs-custom { margin-bottom: 1px; }
</style>
<div class="bill-strip bs-{{ $stripSize }}">
    <div class="bs-rule-navy"></div>
    <div class="bs-rule-blue"></div>
    <div class="bs-body">
        @if (! empty($is_sample))
            <div class="bs-sample-flag">SAMPLE PREVIEW — placeholder data</div>
        @endif

        <table class="bs-head">
            <tr>
                @if ($logo_data_uri)
                    <td style="width: {{ $stripSize === 'third' ? '82px' : '112px' }};"><img src="{{ $logo_data_uri }}" class="bs-logo" alt="logo"></td>
                @endif
                <td>
                    <div class="bs-name">{{ $company?->name }}</div>
                    @if ($stripSize === 'third')
                        <div class="bs-sub">{{ $company?->location }}@if ($company?->email) &nbsp;&middot;&nbsp; {{ $company->email }}@endif</div>
                    @else
                        <div class="bs-sub">{{ $company?->location }}</div>
                        @if ($company?->email)
                            <div class="bs-sub">{{ $company->email }}</div>
                        @endif
                    @endif
                </td>
                <td style="text-align: right; width: 32%;">
                    <span class="bs-pill">BILL</span><br>
                    <span class="bs-period">{{ $period_label }}</span>
                </td>
            </tr>
        </table>

        <table class="bs-meta">
            <tr>
                <td>Bill No &nbsp;<b>{{ $bill_number }}</b></td>
                <td style="text-align: center;">Issued &nbsp;<b>{{ now()->format('d M Y') }}</b></td>
                <td style="text-align: right;">Pay before &nbsp;<b class="bs-deadline">{{ $deadline }}</b></td>
            </tr>
        </table>

        <table class="bs-fields{{ $blank ? ' bs-handwrite' : '' }}">
            <tr>
                <td class="bs-label" style="width: 19%;">Customer</td>
                <td colspan="3"><b>{{ $customer->name }}</b>@if ($blank)&nbsp;@endif</td>
            </tr>
            <tr>
                <td class="bs-label">{{ $blank ? 'Blank bill' : 'Account Code' }}</td>
                <td style="width: 31%;">@if ($blank)<span class="bs-blank-flag">Filled in by hand</span>@else{{ $account_code }}@endif</td>
                <td class="bs-label" style="width: 19%;">Tel</td>
                <td>{{ $customer->phone }}</td>
            </tr>
            <tr>
                <td class="bs-label">Zone</td>
                <td>{{ $customer->zone?->name }}</td>
                <td class="bs-label">Location</td>
                <td>{{ $customer->location }}</td>
            </tr>
        </table>

        <table class="bs-money">
            <tr class="bs-shade">
                <td>Previous Balance / Arrears</td>
                <td class="bs-val">@if ($blank)<span class="bs-write">{{ $writeIn }}</span> FCFA @else{{ number_format((float) $manuscript->total_arrears, 2) }} FCFA @endif</td>
            </tr>
            <tr>
                <td>Net Monthly Bill</td>
                <td class="bs-val">@if ($blank && $blank_price === null)<span class="bs-write">{{ $writeIn }}</span> FCFA @else{{ number_format((float) $manuscript->bill, 2) }} FCFA @endif</td>
            </tr>
            <tr class="bs-shade">
                <td>Credit Balance</td>
                <td class="bs-val">@if ($blank)<span class="bs-write">{{ $writeIn }}</span> FCFA @else{{ number_format((float) $manuscript->credit, 2) }} FCFA @endif</td>
            </tr>
            {{-- Corrected by a bill cancellation (2026-12-06). --}}
            @if (empty($blank) && $manuscript->isCorrected())
                <tr>
                    <td colspan="2" style="color: #b91c1c; font-weight: bold;">CORRECTED BILL — {{ number_format((float) $manuscript->cancelled_value, 2) }} FCFA of this month's bill was cancelled.</td>
                </tr>
            @endif
            {{-- Installation fee / one-off charges still owed — their own
                 lines, never part of the total due
                 (docs/plans/installation-and-promotions.md, D1). --}}
            @if ((float) ($installation_balance ?? 0) > 0)
                <tr class="bs-extra">
                    <td>Installation balance (not in total)</td>
                    <td class="bs-val">{{ number_format((float) $installation_balance, 2) }} FCFA</td>
                </tr>
            @endif
            @foreach ($one_off_balances ?? [] as $oneOff)
                <tr class="bs-extra">
                    <td>{{ $oneOff['label'] }} (not in total)</td>
                    <td class="bs-val">{{ number_format((float) $oneOff['amount'], 2) }} FCFA</td>
                </tr>
            @endforeach
        </table>

        <table class="bs-total">
            <tr>
                <td>
                    <div class="bs-total-label">TOTAL AMOUNT DUE</div>
                    @unless ($blank)
                        <div class="bs-total-words">{{ \App\Support\AmountInWords::convert($manuscript->total_bill) }}</div>
                    @endunless
                </td>
                <td class="bs-total-val">@if ($blank)<span>....................</span> @else{{ number_format((float) $manuscript->total_bill, 2) }} @endif<span>FCFA</span></td>
            </tr>
        </table>

        <table class="bs-bottom">
            <tr>
                @if ($company?->momo_number || $brand['support'])
                    <td style="width: 46%;" class="bs-momo">
                        @if ($company?->momo_number)
                            <div class="bs-momo-label">MOMO PAYMENT</div>
                            <div class="bs-momo-value">{{ $company->momo_number }}@if ($company->momo_name) &mdash; {{ $company->momo_name }}@endif</div>
                        @endif
                        @if ($brand['support'])
                            <div class="bs-momo-label bs-support-label">COMPLAINTS / SUPPORT</div>
                            <div class="bs-momo-value">{{ $brand['support'] }}</div>
                        @endif
                    </td>
                @endif
                <td class="bs-notice">
                    @if ($notes !== [])
                        <div class="bs-notes">{{ implode(' ', $notes) }}</div>
                    @endif
                    @if ($brand['custom_note'])
                        <div class="bs-custom">{{ $brand['custom_note'] }}</div>
                    @endif
                    Pay before the deadline to avoid disconnection. Reconnection: balance plus a <b>{{ $fine }} FCFA</b> fine.
                </td>
            </tr>
        </table>
    </div>
    {{-- The logo, faded, over the middle of the card (BillBranding) —
         last, so the shaded rows don't hide it; at 5–8% the text stays
         clear and a photocopy loses it. --}}
    @if ($brand['watermark'])
        <img src="{{ $brand['watermark'] }}" class="bs-watermark" alt="">
    @endif
</div>
