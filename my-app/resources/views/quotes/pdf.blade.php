<?php
    $legCount = count($itineraryLegs);
    // Client price as a whole number with a thousands comma: 39,000.
    $wholeAmount = fn (float $amount) => number_format(round($amount), 0, '.', ',');
    $durationLabel = function (int $minutes) {
        return sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
    };
    $logoPath = resource_path('images/logo.png');
    $logoData = is_file($logoPath)
        ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath))
        : null;
    // Date only, in Romanian local time (the app itself runs in UTC, which
    // would print yesterday's date for a quote made just after midnight).
    $generatedOn = now('Europe/Bucharest')->format('d M Y');
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Quotation {{ $quoteRequest->quotation_reference }}</title>
    <style>
        {{-- Shared with contracts/pdf.blade.php by design — same design
             system, so most of this is intentionally identical rather than
             reinvented. Only what's specific to a quotation's own content
             (the aircraft cards) is new. --}}
        :root {
            /* Premier Sky brand accent, matched to the logo's wing color —
               same variable contracts/pdf.blade.php defines, needed here
               too now that a manually-created quote's multi-leg Itinerary
               table uses the same .leg-label styling as a Contract's. */
            --accent-gold: #873F1E;
        }

        /* Top margin = room for the fixed page header (logo + ref/date),
           bottom margin = room for the one-line fixed footer + brand bar.
           The same on every page, so content can never run under either.
           Top = header's own 22px offset + its 40px height + ~41px of
           breathing room before the content starts. */
        @page {
            margin: 103px 45px 44px 45px;
        }

        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 10.5px;
            color: #111827;
        }

        /* Warm-grey page colour, full bleed. A background on body only
           fills the content area in dompdf, so this fixed layer is stretched
           over the whole sheet (out through the @page margins) and sent
           behind everything with z-index -1. Repeats on every page. */
        .page-bg {
            position: fixed;
            top: -103px;
            left: -45px;
            right: -45px;
            bottom: -44px;
            background-color: #F4F2EE;
            z-index: -1;
        }

        h1, h2, h3 {
            margin: 0;
            padding: 0;
            color: #111827;
        }

        /* --- Page header (repeats on every page) ---
           position: fixed + a negative top places it inside the @page top
           margin, so dompdf draws it on every page above the content. */
        .page-header {
            position: fixed;
            /* -(top margin) + 22px: the header stays 22px below the page's
               top edge however the margin changes; only content moves. */
            top: -81px;
            left: 0;
            right: 0;
            height: 40px;
        }

        .page-header table {
            width: 100%;
            border-collapse: collapse;
        }

        .page-header td {
            padding: 0;
            vertical-align: middle;
        }

        .page-header .logo-cell img {
            /* Width only — logo.png is cropped tight to its artwork, so an
               unset height keeps its proportions (setting both stretched it). */
            width: 156px; /* ~34px tall at the logo's 891x195 ratio */
        }

        .page-header .meta-cell {
            text-align: right;
            white-space: nowrap;
            font-size: 7.5px;
            letter-spacing: 1.4px;
            color: #6b7280;
        }

        .page-header .meta-label {
            text-transform: uppercase;
        }

        .page-header .meta-ref {
            color: #8A5E4B;
            font-weight: bold;
        }

        .page-header .meta-gap {
            padding-left: 18px;
        }

        /* --- Footer (repeats on every page): one small line + brand bar --- */
        .footer-compact {
            position: fixed;
            bottom: -26px;
            left: 0;
            right: 0;
            height: 14px;
        }

        .footer-compact table {
            width: 100%;
            border-collapse: collapse;
        }

        .footer-compact td {
            padding: 0;
            font-size: 8px;
            line-height: 1.3;
            color: #9ca3af;
            vertical-align: bottom;
        }

        .footer-compact .footer-page {
            text-align: right;
            white-space: nowrap;
            padding-left: 12px;
        }

        /* Thin brand bar flush with the bottom edge of every page,
           spanning the full width (out through the side margins). */
        .footer-bar {
            position: fixed;
            bottom: -44px;
            left: -45px;
            right: -45px;
            height: 4px;
            background-color: #A77A67;
        }

        .quotation-title {
            font-size: 14px;
            font-weight: bold;
            letter-spacing: 0.5px;
            color: #111827;
            padding-bottom: 10px;
            margin-bottom: 18px;
            border-bottom: 2px solid #111827;
        }

        .section {
            margin-bottom: 20px;
            clear: both;
        }

        .section-title {
            font-size: 9.5px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: #111827;
            margin-bottom: 6px;
            border-bottom: 1px solid #e5e7eb;
            padding-bottom: 4px;
        }

        .box {
            background-color: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            padding: 8px 10px;
        }

        .client-name {
            font-size: 9.5px;
            font-weight: bold;
        }

        .client-vat {
            margin-top: 3px;
            color: #374151;
        }

        .client-address {
            margin-top: 3px;
            color: #374151;
            white-space: pre-line;
        }

        table.specs {
            width: 100%;
            border-collapse: collapse;
            background-color: #ffffff;
        }

        table.specs th, table.specs td {
            border: 1px solid #e5e7eb;
            padding: 6px 7px;
            text-align: left;
        }

        table.specs th {
            background-color: #f9fafb;
            text-transform: uppercase;
            font-size: 8px;
            letter-spacing: 0.4px;
            color: #6b7280;
        }

        table.specs td {
            font-size: 9.5px;
            font-weight: bold;
            color: #111827;
            padding: 7px 7px;
        }

        table.specs th.nowrap-col, table.specs td.nowrap-col {
            white-space: nowrap;
        }

        table.specs td.leg-label {
            font-weight: bold;
            color: var(--accent-gold);
            white-space: nowrap;
        }

        table.specs tr.total-row td {
            background-color: #f9fafb;
        }

        table.specs td.total-label {
            text-align: right;
            text-transform: uppercase;
            font-size: 8px;
            letter-spacing: 0.4px;
            color: #6b7280;
        }

        /* --- Aircraft cards: two per page, from page 2 on ---
           Built only from tables (dompdf has no flexbox/grid). Every size
           here in px; photo boxes must match PHOTO_BOXES in
           QuoteRequestController, which pre-crops each photo to them. */
        .card-page {
            page-break-before: always;
        }

        /* "OPTION 01" + its card travel together, never split by a page. */
        .card-block {
            page-break-inside: avoid;
        }

        .card-block + .card-block {
            margin-top: 26px;
        }

        .card {
            background-color: #ffffff;
            border: 1px solid #E7E2DA;
            border-radius: 16px;
            page-break-inside: avoid;
        }

        table.photos {
            width: 701px;
            border-collapse: collapse;
        }

        table.photos td {
            padding: 0;
        }

        table.photos td.photo-gap {
            width: 4px;
            background-color: #ffffff;
        }

        table.photos img {
            display: block;
            height: 200px;
        }

        img.photo-left {
            width: 418px;
            border-top-left-radius: 15px;
        }

        img.photo-right {
            width: 279px;
            border-top-right-radius: 15px;
        }

        img.photo-full {
            width: 701px;
            border-top-left-radius: 15px;
            border-top-right-radius: 15px;
        }

        .card-body {
            padding: 16px 20px 18px 20px;
        }

        /* Sits above the card, on the page background. */
        .option-number {
            margin: 0 0 8px 2px;
            font-size: 12px;
            font-weight: bold;
            letter-spacing: 3px;
            text-transform: uppercase;
            color: #8A5E4B;
        }

        .aircraft-name {
            margin-top: 0;
            font-size: 19px;
            font-weight: bold;
            color: #1B2A4A;
        }

        .aircraft-category {
            margin-top: 2px;
            font-size: 8.5px;
            color: #6b7280;
        }

        /* Specs: thin top/bottom rules, thin vertical dividers between cells. */
        table.spec-row {
            width: 100%;
            border-collapse: collapse;
            margin-top: 12px;
            border-top: 1px solid #E7E2DA;
            border-bottom: 1px solid #E7E2DA;
        }

        table.spec-row td {
            padding: 8px 0 8px 12px;
            vertical-align: top;
            border-left: 1px solid #E7E2DA;
        }

        table.spec-row td.first {
            padding-left: 0;
            border-left: none;
        }

        .spec-label {
            font-size: 6.5px;
            letter-spacing: 1px;
            text-transform: uppercase;
            color: #8b8f98;
        }

        .spec-value {
            margin-top: 3px;
            font-size: 11.5px;
            font-weight: bold;
            color: #1B2A4A;
            white-space: nowrap;
        }

        /* Amenities (left) and price box (right) share the card's last row. */
        /* Fixed layout + explicit widths (card body is 661px inside its
           padding): a long row of pills wraps inside its own cell instead
           of widening the table and pushing the price box off the card. */
        table.card-bottom {
            width: 661px;
            table-layout: fixed;
            border-collapse: collapse;
            margin-top: 12px;
        }

        table.card-bottom td {
            padding: 0;
            vertical-align: bottom;
        }

        td.amenities-cell {
            width: 471px;
            padding-right: 14px;
        }

        td.price-cell {
            width: 176px;
        }

        .amenity-pill {
            display: inline-block;
            border: 1px solid #D9C9BF;
            border-radius: 11px;
            padding: 3px 9px 3px 7px;
            margin: 5px 5px 0 0;
            font-size: 8px;
            color: #374151;
            white-space: nowrap;
        }

        .amenity-pill img {
            width: 11px;
            height: 11px;
            margin-right: 4px;
            vertical-align: -2px;
        }

        /* Fixed width + margin-left:auto pins the box to the card's right
           edge whatever width dompdf hands the cell. */
        .price-box {
            width: 132px;
            margin-left: auto;
            background-color: #1B2A4A;
            border-radius: 10px;
            padding: 8px 14px 9px 14px;
            color: #ffffff;
            text-align: right;
        }

        .price-label {
            font-size: 6.5px;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            color: #c9d0dd;
        }

        .price-amount {
            margin-top: 2px;
            font-size: 16px;
            font-weight: bold;
        }

        .price-currency {
            font-size: 9px;
            font-weight: bold;
            letter-spacing: 0.5px;
        }

        .standard-notes {
            font-size: 7.5px;
            line-height: 1.5;
            color: #6b7280;
        }

        .standard-notes ul {
            margin: 0;
            padding-left: 12px;
        }

        .standard-notes li {
            margin-bottom: 3px;
        }

        .standard-notes li:last-child {
            margin-bottom: 0;
        }
    </style>
</head>
<body>

    {{-- Fixed layers first, so dompdf repeats them on every page. --}}
    <div class="page-bg"></div>

    <div class="page-header">
        <table>
            <tr>
                <td class="logo-cell">@include('pdf.partials.logo')</td>
                <td class="meta-cell">
                    <span class="meta-label">Quote ref</span>
                    <span class="meta-ref">{{ $quoteRequest->quotation_reference }}</span>
                    <span class="meta-gap meta-label">Generated</span>
                    <span>{{ $generatedOn }}</span>
                </td>
            </tr>
        </table>
    </div>

    @include('pdf.partials.footer-compact')

    <h1 class="quotation-title">QUOTATION</h1>

    <div class="section">
        <div class="section-title">Client</div>
        <div class="box">
            <div class="client-name">{{ $client->company_name ?? 'Untitled client' }}</div>
            @if ($client->vat_code)
                <div class="client-vat">VAT: {{ $client->vat_code }}</div>
            @endif
            @if ($client->address)
                <div class="client-address">{{ $client->address }}</div>
            @endif
        </div>
    </div>

    <div class="section">
        <div class="section-title">Itinerary</div>
        <table class="specs">
            <thead>
                <tr>
                    @if ($legCount > 1)
                        <th class="nowrap-col">Leg</th>
                    @endif
                    <th class="nowrap-col">Date</th>
                    <th>From</th>
                    <th>To</th>
                    <th class="nowrap-col">Take-off</th>
                    <th class="nowrap-col">Arrival</th>
                    @if ($showFlightTime)
                        <th class="nowrap-col">Flight Time</th>
                    @endif
                    <th class="nowrap-col">Pax</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($itineraryLegs as $index => $leg)
                    <tr>
                        @if ($legCount > 1)
                            <td class="leg-label">{{ $index + 1 }}</td>
                        @endif
                        <td class="nowrap-col">{{ $leg['date'] ?? '—' }}</td>
                        <td>{{ $leg['departure'] ?? '—' }}</td>
                        <td>{{ $leg['arrival'] ?? '—' }}</td>
                        <td class="nowrap-col">{{ $leg['departure_time'] ?? '—' }}</td>
                        <td class="nowrap-col">{{ $leg['arrival_time'] ?? '—' }}</td>
                        @if ($showFlightTime)
                            <td class="nowrap-col">
                                {{ $leg['flight_duration_minutes'] !== null ? $durationLabel($leg['flight_duration_minutes']) : '—' }}
                            </td>
                        @endif
                        <td class="nowrap-col">{{ $leg['pax'] ?? '—' }}</td>
                    </tr>
                @endforeach
                @if (($totalFlightMinutes ?? null) !== null && $showFlightTime)
                    <tr class="total-row">
                        <td colspan="{{ $legCount > 1 ? 6 : 5 }}" class="total-label">Total flight time</td>
                        <td class="nowrap-col">{{ $durationLabel($totalFlightMinutes) }}</td>
                        <td></td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>

    <div class="section standard-notes">
        <ul>
            <li>Departure and arrival times are given according to the local time zone of the origin/destination airports.</li>
            <li>Schedule changes will take into account crew duty limitations as well as slots and permits.</li>
            <li>Costs for de-icing, or for parking the aircraft in a hangar to avoid de-icing, are not included in the flight price. Premier Sky has the right to charge these costs separately, upon presentation of supporting documents.</li>
        </ul>
    </div>

    {{-- Page 1 is the intro above; aircraft cards start on page 2, two per
         page. Nothing here may name the operator or the registration. --}}
    @foreach (array_chunk($offers, 2, true) as $pair)
        {{-- padding-top centres this page's card(s) vertically; measured
             by QuoteRequestController::cardPageOffsets() in a first
             layout pass (dompdf can't centre vertically on its own). --}}
        <div class="card-page" data-card-page="{{ $loop->index }}" style="padding-top: {{ ($cardPageOffsets ?? [])[$loop->index] ?? 0 }}px">
            @foreach ($pair as $index => $offer)
              <div class="card-block">
                <div class="option-number">Option {{ sprintf('%02d', $index + 1) }}</div>
                <div class="card">
                    @if (count($offer['photos']) > 0)
                        <table class="photos">
                            <tr>
                                @foreach ($offer['photos'] as $photoIndex => $photo)
                                    @if ($photoIndex > 0)
                                        <td class="photo-gap"></td>
                                    @endif
                                    <td><img class="photo-{{ $photo['box'] }}" src="{{ $photo['src'] }}" alt="Aircraft photo"></td>
                                @endforeach
                            </tr>
                        </table>
                    @endif

                    <div class="card-body">
                        <div class="aircraft-name">{{ $offer['aircraft_type'] }}</div>
                        @if ($offer['category'])
                            <div class="aircraft-category">{{ $offer['category'] }}</div>
                        @endif

                        @if (count($offer['specs']) > 0)
                            <table class="spec-row">
                                <tr>
                                    @foreach ($offer['specs'] as $specIndex => $spec)
                                        <td class="{{ $specIndex === 0 ? 'first' : '' }}" style="width: {{ round(100 / count($offer['specs']), 2) }}%">
                                            <div class="spec-label">{{ $spec['label'] }}</div>
                                            <div class="spec-value">{{ $spec['value'] }}</div>
                                        </td>
                                    @endforeach
                                </tr>
                            </table>
                        @endif

                        <table class="card-bottom">
                            <tr>
                                <td class="amenities-cell">
                                    @foreach ($offer['amenities'] as $amenity)
                                        <span class="amenity-pill"><img src="{{ $amenity['icon'] }}" alt="">{{ $amenity['label'] }}</span>
                                    @endforeach
                                </td>
                                <td class="price-cell">
                                    <div class="price-box">
                                        <div class="price-label">Total price</div>
                                        @if ($offer['currency'] === null)
                                            {{-- Backstop only: QuoteRequestController::pdf() refuses to
                                                 build a PDF for a selected offer with no price. --}}
                                            <div class="price-amount">Price pending</div>
                                        @else
                                            <div class="price-amount">{{ $wholeAmount($offer['total_price']) }} <span class="price-currency">{{ $offer['currency'] }}</span></div>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>
              </div>
            @endforeach
        </div>
    @endforeach

</body>
</html>
