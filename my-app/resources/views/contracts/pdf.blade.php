<?php
    use App\Services\ContractDocument;

    /**
     * Renders from $doc — the plain array built by ContractDocument (either
     * live from the contract, or a signature request's frozen snapshot), so
     * the PDF a client downloads/signs is byte-for-byte driven by what they
     * saw. $signature (optional) turns it into the signed version:
     * ['image' => data-URI, 'name', 'signed_at_label', 'audit_line'].
     */
    $signature = $signature ?? null;
    $legCount = count($doc['legs']);
    $airportLabel = fn (array $airport) => ContractDocument::airportLabel($airport);
    $durationLabel = fn (int $minutes) => ContractDocument::formatDuration($minutes);
    $formatAmount = fn (float $amount) => ContractDocument::formatAmount($amount);
    $vatPercentage = (float) $doc['vat_percentage'];
    $priceWithVat = ContractDocument::totalWithVat($doc);
    $totalLabel = 'Total ' . $formatAmount($priceWithVat) . ' ' . $doc['currency'];
    $priceBreakdownHtml = $vatPercentage > 0
        ? e($formatAmount((float) $doc['price']) . ' ' . $doc['currency'] . ' + VAT ' . ContractDocument::formatPercentage($vatPercentage) . '% = ') . '<span class="price-total-hero">' . e($totalLabel) . '</span>'
        : e($formatAmount((float) $doc['price']) . ' ' . $doc['currency']);
    $logoPath = resource_path('images/logo.png');
    $logoData = is_file($logoPath)
        ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath))
        : null;
    $termsParagraphs = ContractDocument::termsParagraphs($doc['terms_text'] ?? null);
    $generatedOn = \Carbon\CarbonImmutable::parse($doc['generated_at'])->setTimezone(config('app.display_timezone'))->format('d M Y');
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Charter Agreement {{ $doc['reference_number'] }}</title>
    <style>
        :root {
            /* Premier Sky brand accent, matched to the logo's wing color.
               Referenced via var() below instead of hardcoded so future
               color changes only need this one edit. */
            --accent-gold: #873F1E;
        }

        @page {
            margin: 90px 45px 90px 45px;
        }

        @page :first {
            margin: 30px 45px 90px 45px;
        }

        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 10.5px;
            color: #111827;
        }

        h1, h2, h3 {
            margin: 0;
            padding: 0;
            color: #111827;
        }

        .footer {
            position: fixed;
            bottom: -80px;
            left: 0;
            right: 0;
            height: 56px;
            padding-top: 16px;
            border-top: 1px solid #d1d5db;
            font-size: 7px;
            line-height: 1.6;
            color: #6b7280;
            text-align: center;
        }

        .footer-legal-name {
            font-weight: bold;
            color: #4b5563;
        }

        .footer-contact-row {
            margin-top: 6px;
        }

        table.header-row {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 2px solid #111827;
            margin-bottom: 20px;
        }

        table.header-row td {
            padding: 0 0 12px 0;
            vertical-align: bottom;
        }

        .header-row .meta-cell {
            width: 40%;
            text-align: right;
            font-size: 9.5px;
            color: #4b5563;
        }

        .agreement-title {
            font-size: 14px;
            font-weight: bold;
            letter-spacing: 0.5px;
            color: #111827;
        }

        .header-row .logo-cell {
            vertical-align: bottom;
        }

        .header-row .logo-cell img {
            /* Only width is set here — logo.png is cropped tight to its
               artwork (891x195), so height is left unset and scales
               proportionally from that intrinsic ratio. A fixed height
               alongside a fixed width previously stretched the logo. */
            width: 185px;
            margin-bottom: 70px;
        }

        .section {
            margin-bottom: 36px;
            clear: both;
        }

        .section-charterer {
            margin-bottom: 14px;
        }

        .section-itinerary {
            margin-bottom: 14px;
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
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            padding: 10px 12px;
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

        table.specs td.leg-label {
            font-weight: bold;
            color: var(--accent-gold);
            white-space: nowrap;
        }

        table.specs th.date-col, table.specs td.date-col {
            white-space: nowrap;
        }

        table.specs th.nowrap-col, table.specs td.nowrap-col {
            white-space: nowrap;
        }

        table.side-by-side {
            width: 100%;
            border-collapse: collapse;
        }

        table.side-by-side td {
            width: 50%;
            vertical-align: top;
            padding: 0;
        }

        table.side-by-side td.left-cell {
            padding-right: 8px;
        }

        table.side-by-side td.right-cell {
            padding-left: 8px;
        }

        .price-amount {
            font-size: 9.5px;
            font-weight: bold;
            color: #111827;
        }

        .price-total-hero {
            font-size: 11px;
            font-weight: bold;
        }

        .aircraft-model {
            font-size: 9.5px;
            font-weight: bold;
        }

        .text-block {
            white-space: pre-line;
            color: #374151;
        }

        .placeholder-note {
            color: #9ca3af;
            font-style: italic;
        }

        .terms-block {
            margin-top: 7px;
        }

        .terms-block:first-child {
            margin-top: 0;
        }

        .terms-block.has-heading {
            margin-top: 15px;
        }

        .terms-block.has-heading:first-child {
            margin-top: 0;
        }

        .terms-heading {
            font-weight: bold;
            margin-bottom: 4px;
        }

        .terms-title {
            text-align: center;
        }

        .terms-body {
            color: #374151;
        }

        .terms-line {
            margin: 0 0 6px;
        }

        .terms-line:last-child {
            margin-bottom: 0;
        }

        .section-aircraft-price {
            margin-bottom: 12px;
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

        .signature-note {
            font-size: 7.5px;
            line-height: 1.5;
            color: #6b7280;
            margin-bottom: 8px;
        }

        .terms-page {
            page-break-before: always;
            font-size: 9px;
        }

        .terms-repeating-header {
            position: fixed;
            top: -70px;
            left: 0;
            right: 0;
        }

        table.terms-header-row {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 1px solid #d1d5db;
            padding-bottom: 10px;
        }

        table.terms-header-row td {
            padding-bottom: 10px;
            vertical-align: middle;
        }

        .terms-header-row .terms-logo-cell img {
            /* See .header-row .logo-cell img's comment — same reasoning,
               height left unset so it scales proportionally. */
            width: 70px;
        }

        .terms-header-row .terms-ref-cell {
            text-align: right;
            font-size: 8.5px;
            color: #6b7280;
        }

        .signatures-section {
            position: absolute;
            left: 0;
            right: 0;
            bottom: -10px;
        }

        table.signatures {
            width: 100%;
            border-collapse: collapse;
        }

        table.signatures td {
            width: 50%;
            padding-top: 8px;
            font-size: 9.5px;
            color: #4b5563;
        }

        table.signatures td.right-cell {
            padding-left: 24px;
            border-left: 1px solid #d1d5db;
        }

        table.signatures td.left-cell {
            padding-right: 24px;
        }

        .signature-line {
            height: 28px;
            border-bottom: 1px solid #9ca3af;
        }

        .signature-line-signed {
            height: 44px;
            position: relative;
        }
        .signature-image {
            height: 42px;
            max-width: 220px;
        }
        .signature-meta {
            margin-top: 2px;
            font-size: 8px;
            color: #4b5563;
        }
        .audit-trail {
            margin-top: 14px;
            padding-top: 6px;
            border-top: 1px solid #e5e7eb;
            font-size: 7px;
            line-height: 1.4;
            color: #6b7280;
            word-wrap: break-word;
        }
        .signature-label {
            margin-top: 4px;
            font-size: 8px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: #9ca3af;
        }
    </style>
</head>
<body>

    @include('pdf.partials.footer')

    <div class="terms-repeating-header">
        <table class="terms-header-row">
            <tr>
                <td class="terms-logo-cell">
                    @include('pdf.partials.logo')
                </td>
                <td class="terms-ref-cell">
                    Contract Ref: {{ $doc['reference_number'] }}
                </td>
            </tr>
        </table>
    </div>

    <table class="header-row">
        <tr>
            <td class="logo-cell">
                <div>@include('pdf.partials.logo')</div>
                <h1 class="agreement-title">CHARTER AGREEMENT</h1>
            </td>
            <td class="meta-cell">
                <div>Date Generated: {{ $generatedOn }}</div>
                <div>Contract Ref: {{ $doc['reference_number'] }}</div>
            </td>
        </tr>
    </table>

    <div class="section section-charterer">
        <div class="section-title">Charterer</div>
        <div class="box">
            <div class="client-name">{{ $doc['client']['name'] }}</div>
            @if ($doc['client']['vat_code'])
                <div class="client-vat">VAT: {{ $doc['client']['vat_code'] }}</div>
            @endif
            @if ($doc['client']['address'])
                <div class="client-address">{{ $doc['client']['address'] }}</div>
            @endif
        </div>
    </div>

    <div class="section section-itinerary">
        <div class="section-title">Itinerary</div>
        <table class="specs">
            <thead>
                <tr>
                    @if ($legCount > 1)
                        <th class="nowrap-col">Leg</th>
                    @endif
                    <th class="date-col">Date</th>
                    <th>From</th>
                    <th>To</th>
                    <th class="nowrap-col">Take-off</th>
                    <th class="nowrap-col">Arrival</th>
                    <th class="nowrap-col">Flight Time</th>
                    <th class="nowrap-col">Pax</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($doc['legs'] as $index => $leg)
                    <tr>
                        @if ($legCount > 1)
                            <td class="leg-label">{{ $index + 1 }}</td>
                        @endif
                        <td class="date-col">{{ \Carbon\CarbonImmutable::parse($leg['flight_date'])->format('d M Y') }}</td>
                        <td>{{ $airportLabel($leg['departure']) }}</td>
                        <td>{{ $airportLabel($leg['arrival']) }}</td>
                        <td class="nowrap-col">{{ $leg['departure_time'] }}</td>
                        <td class="nowrap-col">{{ $leg['arrival_time'] }}</td>
                        <td class="nowrap-col">{{ $durationLabel($leg['flight_duration_minutes']) }}</td>
                        <td class="nowrap-col">{{ $leg['pax'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="section section-aircraft-price">
        <table class="side-by-side">
            <tr>
                <td class="left-cell">
                    <div class="section-title">Aircraft</div>
                    <div class="box">
                        <div class="aircraft-model">{{ $doc['aircraft_type'] }}</div>
                    </div>
                </td>
                <td class="right-cell">
                    <div class="section-title">Price</div>
                    <div class="box">
                        <div class="price-amount">{!! $priceBreakdownHtml !!}</div>
                    </div>
                </td>
            </tr>
        </table>
    </div>

    <div class="section standard-notes">
        <ul>
            <li>Departure and arrival times are given according to the local time zone of the origin/destination airports</li>
            <li>Schedule changes will take into account crew duty limitations as well as slots and permits.</li>
            <li>Costs for de-icing, or for parking the aircraft in a hangar to avoid de-icing, are not included in the flight price. Premier Sky has the right to charge these costs separately, upon presentation of supporting documents.</li>
        </ul>
    </div>

    @if ($doc['special_information'])
        <div class="section">
            <div class="section-title">Special Information</div>
            <div class="text-block">{{ $doc['special_information'] }}</div>
        </div>
    @endif

    @if ($doc['cancellation_policy'])
        <div class="section">
            <div class="section-title">Cancellation Policy</div>
            <div class="text-block">{{ $doc['cancellation_policy'] }}</div>
        </div>
    @endif

    <div class="section signatures-section">
        <div class="section-title">Signatures</div>
        <p class="signature-note">By signing below, the Charterer accepts and agrees to the Terms and Conditions set out on the following page.</p>
        <table class="signatures">
            <tr>
                <td class="left-cell">
                    @if ($signature)
                        <div class="signature-line signature-line-signed">
                            <img class="signature-image" src="{{ $signature['image'] }}" alt="Charterer signature">
                        </div>
                        <div class="signature-label">Charterer Signature</div>
                        <div class="signature-meta">{{ $signature['name'] }} &middot; {{ $signature['signed_at_label'] }}</div>
                    @else
                        <div class="signature-line"></div>
                        <div class="signature-label">Charterer Signature</div>
                    @endif
                </td>
                <td class="right-cell">
                    <div class="signature-line"></div>
                    <div class="signature-label">Broker Signature</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="terms-page">
        <div class="section">
            @if ($termsParagraphs)
                @foreach ($termsParagraphs as $paragraph)
                    <div class="terms-block @if ($paragraph['heading']) has-heading @endif @if ($paragraph['isTitle']) terms-title @endif">
                        @if ($paragraph['heading'])
                            <div class="terms-heading">{{ $paragraph['heading'] }}</div>
                        @endif
                        @if ($paragraph['lines'])
                            <div class="terms-body">
                                @foreach ($paragraph['lines'] as $line)
                                    <p class="terms-line">{{ $line }}</p>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            @else
                <p class="placeholder-note">[Terms and conditions file not found — add it at app/terms/terms_and_conditions.txt]</p>
            @endif
        </div>
    </div>

    @if ($signature)
        <div class="audit-trail">{{ $signature['audit_line'] }}</div>
    @endif
</body>
</html>
