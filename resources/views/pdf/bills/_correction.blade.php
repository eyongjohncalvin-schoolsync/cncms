{{--
    A bill corrected by a bill cancellation (owner, 2026-12-06,
    App\Models\BillCancellation): the month's bill above is already net of
    what was cancelled; this says so. Inline styles: dompdf, and @include()'d
    from every bill template. Never on a blank bill.

    Expects: $manuscript, optionally $blank.
--}}
@if (empty($blank) && $manuscript->isCorrected())
    <div style="margin: 4px 0 8px; padding: 4px 6px; border: 1.5px solid #b91c1c; color: #b91c1c; font-size: 10px; font-weight: bold;">
        CORRECTED BILL —
        @if ($manuscript->isCancelledMonth())
            this month's bill of {{ number_format((float) $manuscript->cancelled_value, 2) }} FCFA was cancelled.
        @else
            {{ number_format((float) $manuscript->cancelled_value, 2) }} FCFA of this month's bill was cancelled.
        @endif
        Please use this bill, not the earlier one.
    </div>
@endif
