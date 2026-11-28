{{--
    Bulk N-up bill grid — takes $bills (an array of per-bill data arrays,
    each shaped exactly like App\Services\ManuscriptService::billData()'s
    return value, e.g. from billDataForCustomers()), a $density (1/2/3/4),
    and a $template name, and tiles them onto sheets.

    Mechanism, per this cycle's design review:
      - Chunked in PHP via collect($bills)->chunk($density) — one chunk per
        physical sheet/page.
      - Rendered as an HTML <table class="sheet-grid"> per sheet (dompdf has
        no CSS Grid/Flexbox support — confirmed via GitHub issue research
        this session — so this deliberately does NOT attempt either).
      - density 1 -> 1x1 (one full-page bill per sheet).
        density 2 -> 1 column x 2 rows (bill cards are portrait-ish, so
          stacking beats side-by-side for 2-up).
        density 3 -> 1 column x 3 rows (same single-column stack as 2-up,
          one card per third of the sheet).
        density 4 -> 2 columns x 2 rows.
      - The final, possibly-ragged chunk is padded with empty <td>s so every
        row is rectangular — ragged rows destabilize dompdf's table layout.
      - Page breaks between sheets use page-break-after: always on a
        wrapping <div>, computed per-chunk in PHP (not a :last-child CSS
        selector) so the very last sheet doesn't emit a trailing blank page
        — page-break-inside: avoid is deliberately NOT used here (documented
        as unreliable in dompdf: it silently drops explicit column widths).
      - density 2 and 3 always use the 'strip' template (the owner-approved
        2-per-A4 / 3-per-A4 card, no signatures), each card filling its
        half or third of the sheet with a dashed cut line between cards;
        density 4 uses 'compact' (sized for a 1/4 A4 cell); density 1 uses
        whichever of the three templates the tenant selected.
      - The logo data URI is resolved exactly ONCE by the caller (see
        ManuscriptService::billDataForCustomers()'s doc comment on the
        performance bug this fixes) and threaded through every bill's own
        'logo_data_uri' key — this view never calls
        Company::logoDataUri() itself.
--}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Bills</title>
    <style>
        /* dompdf ships a UA default of `@page { margin: 1.2cm }`, so without
           this the usable sheet is only 273mm x 186mm and every N-up row
           height computed against 297mm overflows. Zero it out — the grid
           is full-bleed by design (the cut lines are the dashed cell
           borders) and `body { margin: 0 }` already assumes this. */
        @page {
            margin: 0;
        }
        body {
            font-family: 'DejaVu Sans', sans-serif;
            margin: 0;
            padding: 0;
        }
        table.sheet-grid {
            table-layout: fixed;
            width: 100%;
            margin: 0;
            border-collapse: collapse;
        }
        td.grid-cell {
            vertical-align: top;
            /* dompdf 3.x has NO `box-sizing` support (it throws on the
               property), so `height` below is the CONTENT box — the 6px
               padding (top+bottom) and the collapsed 0.5px border add
               ~3.4mm of chrome per row ON TOP of it. The per-density
               heights computed below already subtract that chrome so
               N rows still sum to <= 297mm. */
            padding: 6px;
            border: 0.5px dashed #999;
            overflow: hidden;
        }
        /* 2-up / 3-up strip cards: no box around the cell, only a dashed
           cut line between cards (border-top on every row but the first). */
        td.grid-cell.strip-cell {
            padding: 4mm 7mm;
            border: none;
        }
        td.grid-cell.strip-cut {
            border-top: 0.5px dashed #8fb3d9;
        }
    </style>
</head>
<body>
@php
    $perPage = in_array((int) $density, [1, 2, 3, 4], true) ? (int) $density : 1;
    $effectiveTemplate = match ($perPage) {
        2, 3 => 'strip',
        4 => 'compact',
        default => $template,
    };
    $isStrip = $effectiveTemplate === 'strip';

    // Cell height. `height` on a <td> is dompdf's CONTENT box (no
    // `box-sizing`); each cell adds ~3.4mm of chrome (6px+6px padding +
    // the 0.5px dashed border).
    //
    // 1-up fills the page. The multi-up cells always render the 'compact'
    // template — ~78mm of content — so they are sized to HUG that content
    // (82mm) rather than divide the sheet into equal 1/2 or 1/3 slices:
    // an equal slice leaves each bill stranded at the top of a much taller
    // cell with a wide band of white space beneath it (owner: "the spacing
    // between the bills is too wide"). Bills now sit close together; the
    // unused bottom of the sheet is just trimmed off after cutting along
    // the dashed rules. N x (82 + 3.4) stays well under 297mm, so the page
    // count is still exactly ceil(N / perPage).
    //
    // The 2-up / 3-up strip cards split the sheet into equal halves /
    // thirds (owner's approved design): `.strip-cell` pads 4mm top and
    // bottom; the slices leave ~5mm slack per row so a bill with extra
    // installation / one-off lines still fits without spilling a page.
    $geometry = match ($perPage) {
        2 => ['rows' => 2, 'cols' => 1, 'height' => '134mm'],
        3 => ['rows' => 3, 'cols' => 1, 'height' => '84mm'],
        4 => ['rows' => 2, 'cols' => 2, 'height' => '82mm'],
        default => ['rows' => 1, 'cols' => 1, 'height' => '293mm'],
    };

    $chunks = collect($bills)->chunk($perPage)->values();
    $lastChunkIndex = $chunks->count() - 1;
@endphp
@foreach ($chunks as $chunkIndex => $chunk)
    @php
        $cells = $chunk->values();
        // Pad the final, possibly-short chunk with nulls so every row is a
        // full rectangle of <td>s — see this file's doc comment above.
        while ($cells->count() < $perPage) {
            $cells->push(null);
        }
        $isLastSheet = $chunkIndex === $lastChunkIndex;
    @endphp
    <div @if (! $isLastSheet) style="page-break-after: always;" @endif>
        <table class="sheet-grid">
            <tbody>
                @for ($row = 0; $row < $geometry['rows']; $row++)
                    <tr>
                        @for ($col = 0; $col < $geometry['cols']; $col++)
                            @php $cell = $cells->get($row * $geometry['cols'] + $col); @endphp
                            <td class="grid-cell{{ $isStrip ? ' strip-cell' : '' }}{{ $isStrip && $row > 0 ? ' strip-cut' : '' }}" style="width: {{ number_format(100 / $geometry['cols'], 4) }}%; height: {{ $geometry['height'] }};">
                                @if ($cell)
                                    @include('pdf.bills.'.$effectiveTemplate, [...$cell, 'strip_size' => $perPage === 3 ? 'third' : 'half'])
                                @endif
                            </td>
                        @endfor
                    </tr>
                @endfor
            </tbody>
        </table>
    </div>
@endforeach
</body>
</html>
