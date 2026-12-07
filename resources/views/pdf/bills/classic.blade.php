{{--
    "Classic Ledger" — formal, ruled two-column letterhead layout (closest
    to the old resources/views/pdf/bill.blade.php's structure), boxed
    sections and an amount-in-words line (no signature lines — a bill is
    not signed). A self-contained fragment (no
    <html>/<head>/<body>) so it can be @include()'d either standalone (see
    pdf/bills/show.blade.php, single-bill printing) or once per cell inside
    the bulk N-up grid (pdf/bills/_grid.blade.php) — every rule below is
    scoped under .bill-classic so several copies can be @include()'d onto
    the same page (density > 1) without leaking styles into a different
    template's cells.

    Expects: $company, $customer, $manuscript, $period_label, $deadline,
    $account_code, $bill_number, $logo_data_uri, optionally $collector_name
    (the zone's responsible collector; the line is left out when it has none)
    and $is_sample (bool, only set by ManuscriptService::sampleBillData()).
--}}
@php
    // Messages, support number and watermark (App\Support\BillBranding).
    // Classic stays black-and-white: no brand colours.
    $brand = $branding ?? \App\Support\BillBranding::for($company);
@endphp
<style>
    .bill-classic { position: relative; }
    .bill-classic .bc-notes { margin-top: 8px; font-size: 11px; font-weight: bold; }
    .bill-classic .bc-custom { margin-top: 4px; font-size: 11px; font-style: italic; }
    .bill-classic .bc-watermark { position: absolute; width: 100mm; left: 50%; margin-left: -50mm; top: 70mm; }
    .bill-classic {
        font-family: 'DejaVu Sans', sans-serif;
        font-size: 11px;
        color: #111;
        border: 1.5px solid #222;
        padding: 10px;
    }
    .bill-classic .bc-sample-flag {
        text-align: center;
        font-weight: bold;
        color: #b91c1c;
        border: 1px dashed #b91c1c;
        padding: 3px;
        margin-bottom: 6px;
        font-size: 10px;
    }
    .bill-classic table.bc-letterhead {
        width: 100%;
        border-bottom: 2px solid #222;
        padding-bottom: 6px;
        margin-bottom: 8px;
    }
    .bill-classic table.bc-letterhead td.bc-logo-cell {
        width: 70px;
        vertical-align: top;
    }
    .bill-classic .bc-logo {
        max-height: 50px;
        max-width: 64px;
    }
    .bill-classic .bc-issuer-name {
        font-size: 15px;
        font-weight: bold;
    }
    .bill-classic .bc-issuer-detail {
        font-size: 9px;
        color: #333;
    }
    .bill-classic td.bc-doc-id {
        text-align: right;
        vertical-align: top;
        font-size: 9px;
    }
    .bill-classic .bc-doc-title {
        font-size: 13px;
        font-weight: bold;
        margin-bottom: 2px;
    }
    .bill-classic table.bc-box {
        width: 100%;
        border: 1px solid #666;
        border-collapse: collapse;
        margin-bottom: 8px;
    }
    .bill-classic table.bc-box td {
        border: 1px solid #999;
        padding: 3px 6px;
        vertical-align: top;
    }
    .bill-classic table.bc-box td.bc-label {
        width: 34%;
        font-weight: bold;
        background: #f2f2f2;
    }
    .bill-classic table.bc-money {
        width: 100%;
        border-collapse: collapse;
        margin-bottom: 4px;
    }
    .bill-classic table.bc-money td {
        padding: 4px 6px;
        border-bottom: 1px solid #ccc;
    }
    .bill-classic table.bc-money td.bc-mval {
        text-align: right;
        font-family: 'DejaVu Sans Mono', monospace;
    }
    .bill-classic table.bc-money tr.bc-total td {
        border-top: 2px solid #222;
        border-bottom: 2px solid #222;
        font-size: 15px;
        font-weight: bold;
        padding-top: 6px;
        padding-bottom: 6px;
    }
    .bill-classic .bc-words {
        font-style: italic;
        font-size: 9.5px;
        margin-bottom: 8px;
        border-top: 1px dashed #999;
        padding-top: 4px;
    }
    .bill-classic .bc-warning {
        font-size: 9px;
        margin-bottom: 8px;
        padding: 4px 6px;
        background: #f6f6f6;
        border: 1px solid #ccc;
    }
    .bill-classic .bc-footer {
        font-size: 8px;
        color: #444;
        margin-top: 6px;
        border-top: 1px solid #ccc;
        padding-top: 4px;
    }
</style>
<div class="bill-classic">
    @if (! empty($is_sample))
        <div class="bc-sample-flag">SAMPLE PREVIEW — placeholder data, no customers exist yet</div>
    @endif

    <table class="bc-letterhead">
        <tr>
            @if ($logo_data_uri)
                <td class="bc-logo-cell"><img src="{{ $logo_data_uri }}" class="bc-logo" alt="{{ $company?->name }} logo"></td>
            @endif
            <td>
                <div class="bc-issuer-name">{{ $company?->name }}</div>
                <div class="bc-issuer-detail">
                    @if ($company?->head_office){{ $company->head_office }}@endif
                    @if ($company?->head_office && $company?->location) &mdash; @endif
                    {{ $company?->location }}
                </div>
                @if ($company?->email)
                    <div class="bc-issuer-detail">{{ $company->email }}</div>
                @endif
            </td>
            <td class="bc-doc-id">
                <div class="bc-doc-title">BILL: {{ $period_label }}</div>
                <div>Bill No: {{ $bill_number }}</div>
                <div>Issued: {{ now()->format('d M Y') }}</div>
                <div>Deadline: {{ $deadline }}</div>
            </td>
        </tr>
    </table>

    <table class="bc-box">
        <tr>
            <td class="bc-label">Customer</td>
            <td>{{ $customer->name }}</td>
        </tr>
        <tr>
            <td class="bc-label">Account Code</td>
            <td>{{ $account_code }}</td>
        </tr>
        <tr>
            <td class="bc-label">Zone</td>
            <td>{{ $customer->zone?->name }}</td>
        </tr>
        @if (! empty($collector_name))
            <tr>
                <td class="bc-label">Collector</td>
                <td>{{ $collector_name }}</td>
            </tr>
        @endif
        <tr>
            <td class="bc-label">Location</td>
            <td>{{ $customer->location }}</td>
        </tr>
        @if ($customer->phone)
            <tr>
                <td class="bc-label">Tel</td>
                <td>{{ $customer->phone }}</td>
            </tr>
        @endif
    </table>

    <table class="bc-money">
        <tr>
            <td>Previous Balance / Arrears</td>
            <td class="bc-mval">{{ number_format((float) $manuscript->total_arrears, 2) }} FCFA</td>
        </tr>
        <tr>
            <td>Net Monthly Bill</td>
            <td class="bc-mval">{{ number_format((float) $manuscript->bill, 2) }} FCFA</td>
        </tr>
        <tr>
            <td>Credit Balance</td>
            <td class="bc-mval">{{ number_format((float) $manuscript->credit, 2) }} FCFA</td>
        </tr>
        <tr class="bc-total">
            <td>TOTAL AMOUNT DUE</td>
            <td class="bc-mval">{{ number_format((float) $manuscript->total_bill, 2) }} FCFA</td>
        </tr>
    </table>

    <div class="bc-words">
        Amount in words: {{ \App\Support\AmountInWords::convert($manuscript->total_bill) }}
    </div>

    @include('pdf.bills._correction')

    {{-- Installation fee still owed — its own line, never part of the
         amount due above (docs/plans/installation-and-promotions.md, D1). --}}
    @if ((float) ($installation_balance ?? 0) > 0)
        <table class="bc-money">
            <tr>
                <td>Installation balance (separate — not in the total above)</td>
                <td class="bc-mval">{{ number_format((float) $installation_balance, 2) }} FCFA</td>
            </tr>
        </table>
    @endif
    @foreach ($one_off_balances ?? [] as $oneOff)
        <table class="bc-money">
            <tr>
                <td>{{ $oneOff['label'] }} (separate — not in the total above)</td>
                <td class="bc-mval">{{ number_format((float) $oneOff['amount'], 2) }} FCFA</td>
            </tr>
        </table>
    @endforeach

    <div class="bc-warning">
        Pay before the deadline above to avoid disconnection. Reconnection after disconnection
        requires payment of the outstanding balance plus a
        {{ number_format((float) ($company?->reconnection_fine ?? 0), 2) }} FCFA reconnection fine.
    </div>

    @if ($brand['notes'] !== [])
        <div class="bc-notes">{{ implode(' ', $brand['notes']) }}</div>
    @endif
    @if ($brand['custom_note'])
        <div class="bc-custom">{{ $brand['custom_note'] }}</div>
    @endif

    <table class="bc-box">
        @if ($company?->momo_number)
            <tr>
                <td class="bc-label">MOMO Payment</td>
                <td>{{ $company->momo_number }} &mdash; {{ $company->momo_name }}</td>
            </tr>
        @endif
        @if ($company?->tech_number)
            <tr>
                <td class="bc-label">Complaints / Support</td>
                <td>{{ $company->tech_number }}</td>
            </tr>
        @endif
    </table>

    @if ($company?->rccm_number || $company?->niu)
        <div class="bc-footer">
            @if ($company->rccm_number) RCCM: {{ $company->rccm_number }} @endif
            @if ($company->rccm_number && $company->niu) &nbsp;|&nbsp; @endif
            @if ($company->niu) NIU: {{ $company->niu }} @endif
        </div>
    @endif
    @if ($brand['watermark'])
        <img src="{{ $brand['watermark'] }}" class="bc-watermark" alt="">
    @endif
</div>
