<?php

namespace App\Services;

/**
 * Turns a raw Avinode notification email body into structured quote offers.
 *
 * Pure/stateless on purpose — no IMAP, no Eloquent, no I/O. It takes a
 * string, returns an array. That's what makes it possible to unit-test
 * against saved fixtures (tests/fixtures/avinode-emails) without touching
 * the mailbox, and it's what QuoteEmailSearcher's results get run through
 * once retrieval is wired to parsing.
 *
 * Only ACCEPTED aircraft lines become offers. DECLINED and UNANSWERED lines
 * are real information (a full picture of who was asked), but they're not
 * bookable, so they're dropped here entirely — see parseAircraftLines().
 *
 * The subject line is never consulted. Real Avinode subjects are
 * inconsistent (a "Message for Trip X" subject can still carry a fully
 * accepted offer in the body — see sample-2 in the fixtures), so every
 * field is derived from the body's own "Aircraft" section and, when
 * present, that offer's detail block.
 */
class AvinodeQuoteEmailParser
{
    /**
     * @return array{offers: list<array<string, mixed>>}
     */
    public function parse(string $rawBody): array
    {
        $body = $this->normalize($rawBody);

        $acceptedLines = array_values(array_filter(
            $this->parseAircraftLines($this->extractSection($body, 'Aircraft', 'Seller')),
            fn (array $line) => $line['status'] === 'ACCEPTED'
        ));

        if ($acceptedLines === []) {
            return ['offers' => []];
        }

        $sellerFallbackOperator = $this->extractSellerOperator($body);
        $requested = $this->extractRequestedLegs($body);
        $detailBlocks = $this->extractDetailBlocks($body);

        $offers = [];

        foreach ($acceptedLines as $line) {
            $detail = $this->matchDetailBlock($line, $detailBlocks);

            $operator = $line['operated_by']
                ?? $detail['operated_by']
                ?? $sellerFallbackOperator;

            [$legs, $legsMatched] = $this->mergeLegs($requested['legs'], $detail['legs'] ?? []);

            // Anything that looked like a leg but couldn't be read, or an
            // operator schedule that doesn't line up with the requested
            // legs, means the list above may be short — say so rather than
            // quietly showing a partial trip.
            $incomplete = $legs === []
                || $requested['unparsed'] > 0
                || ($detail['unparsed_rows'] ?? 0) > 0
                || ! $legsMatched;

            $offers[] = [
                'avinode_request_id' => $detail['request_id'] ?? null,
                'operator_name' => $operator,
                'aircraft_type' => $line['type'],
                'aircraft_registration' => $line['registration'],
                'offered_price' => $line['price'],
                'offered_currency' => $line['currency'],
                'year_of_make' => $detail['year_of_make'] ?? null,
                'max_pax' => $detail['max_pax'] ?? null,
                // Whole-trip totals: for a single leg these are exactly
                // that leg's own figures, as they always were.
                'distance_nm' => $this->sumLegs($legs, 'distance_nm'),
                'flight_duration' => $this->formatMinutes($this->sumLegs($legs, 'flight_minutes')),
                // Not persisted as quote_offers columns — re-derived from
                // raw_email_body whenever the offer is displayed instead.
                // Per leg, the detail block (this specific operator's own
                // quoted schedule) wins over the top-level "Itinerary" line
                // (the client's original request) when both exist, since
                // the two can genuinely differ — see sample-4's fixture.
                'itinerary' => $this->summarizeItinerary($legs, $incomplete),
            ];
        }

        return ['offers' => $offers];
    }

    /**
     * The trip-level fields every consumer already reads (first leg's
     * departure, last leg's arrival — the same summary
     * TripScheduleResolver::summarizeLegs() gives a manual quote), plus
     * the full ordered leg list and whether it may be missing legs.
     *
     * @param  list<array<string, mixed>>  $legs
     * @return array<string, mixed>
     */
    private function summarizeItinerary(array $legs, bool $incomplete): array
    {
        $first = $legs[0] ?? [];
        $last = $legs === [] ? [] : $legs[count($legs) - 1];

        return [
            'departure_date' => $first['date'] ?? null,
            'departure_airport' => $first['departure_airport'] ?? null,
            'arrival_airport' => $last['arrival_airport'] ?? null,
            // Bare ICAO codes, separate from the display strings above —
            // lets a consumer (the Quotation PDF) look the airport up
            // against our own Airports table for its full name/IATA code,
            // the same way Contracts do.
            'departure_icao' => $first['departure_icao'] ?? null,
            'arrival_icao' => $last['arrival_icao'] ?? null,
            'departure_time' => $first['departure_time'] ?? null,
            'arrival_time' => $last['arrival_time'] ?? null,
            'pax' => $first['pax'] ?? null,
            'legs' => $legs,
            'legs_incomplete' => $incomplete,
        ];
    }

    /**
     * Combine the client's requested legs (top "Itinerary" section:
     * airports with city names, PAX) with this operator's own schedule
     * table (times, flight time, distance), leg by leg, in order.
     *
     * Same legs on both sides, in the same order — the normal case —
     * pairs them up by position. Otherwise each requested leg takes the
     * first unused operator row on the same route, and the result is
     * reported as not fully matched.
     *
     * @param  list<array<string, mixed>>  $requested
     * @param  list<array<string, mixed>>  $quoted
     * @return array{0: list<array<string, mixed>>, 1: bool} legs, and whether both sides lined up
     */
    private function mergeLegs(array $requested, array $quoted): array
    {
        if ($requested === []) {
            return [array_map(fn (array $row) => $this->overlayQuotedLeg(null, $row), $quoted), true];
        }

        if ($quoted === []) {
            return [array_map(fn (array $leg) => $this->overlayQuotedLeg($leg, null), $requested), true];
        }

        // A single leg pairs as it always did, even if the operator quoted
        // a different airport; several legs pair by position only when
        // every position is the same route.
        $samePositions = count($requested) === count($quoted) && (count($requested) === 1 || array_filter(
            array_map(null, $requested, $quoted),
            fn (array $pair) => $pair[0]['departure_icao'] !== $pair[1]['departure_icao'] || $pair[0]['arrival_icao'] !== $pair[1]['arrival_icao']
        ) === []);

        if ($samePositions) {
            return [array_map(
                fn (array $leg, array $row) => $this->overlayQuotedLeg($leg, $row),
                $requested,
                $quoted
            ), true];
        }

        $unused = $quoted;
        $legs = [];

        foreach ($requested as $leg) {
            $row = null;

            foreach ($unused as $key => $candidate) {
                if ($candidate['departure_icao'] === $leg['departure_icao'] && $candidate['arrival_icao'] === $leg['arrival_icao']) {
                    $row = $candidate;
                    unset($unused[$key]);

                    break;
                }
            }

            $legs[] = $this->overlayQuotedLeg($leg, $row);
        }

        return [$legs, false];
    }

    /**
     * One leg in its final shape. Either side may be missing: a requested
     * leg with no operator row (no schedule table in the email), or an
     * operator row with no requested line to pair it with (no top-level
     * Itinerary section), in which case the bare ICAO code stands in for
     * the airport's display text.
     *
     * @param  array<string, mixed>|null  $requested
     * @param  array<string, mixed>|null  $quoted
     * @return array{date: ?string, departure_airport: ?string, arrival_airport: ?string, departure_icao: ?string, arrival_icao: ?string, departure_time: ?string, arrival_time: ?string, pax: ?int, flight_duration: ?string, flight_minutes: ?int, distance_nm: ?int}
     */
    private function overlayQuotedLeg(?array $requested, ?array $quoted): array
    {
        $flightDuration = $quoted['flight_duration'] ?? null;

        return [
            'date' => $quoted['date'] ?? $requested['date'] ?? null,
            'departure_airport' => $requested['departure_airport'] ?? $quoted['departure_icao'] ?? null,
            'arrival_airport' => $requested['arrival_airport'] ?? $quoted['arrival_icao'] ?? null,
            'departure_icao' => $requested['departure_icao'] ?? $quoted['departure_icao'] ?? null,
            'arrival_icao' => $requested['arrival_icao'] ?? $quoted['arrival_icao'] ?? null,
            'departure_time' => $quoted['departure_time'] ?? $requested['time'] ?? null,
            'arrival_time' => $quoted['arrival_time'] ?? null,
            'pax' => $requested['pax'] ?? $quoted['pax'] ?? null,
            'flight_duration' => $flightDuration,
            'flight_minutes' => $this->durationToMinutes($flightDuration),
            'distance_nm' => $quoted['distance_nm'] ?? null,
        ];
    }

    /**
     * Sum of one numeric field across every leg — null unless every leg
     * has it, so a total is never silently short by a missing leg.
     *
     * @param  list<array<string, mixed>>  $legs
     */
    private function sumLegs(array $legs, string $field): ?int
    {
        if ($legs === []) {
            return null;
        }

        $total = 0;

        foreach ($legs as $leg) {
            if ($leg[$field] === null) {
                return null;
            }

            $total += $leg[$field];
        }

        return $total;
    }

    /**
     * "01:45" -> 105. Null for anything else.
     */
    private function durationToMinutes(?string $duration): ?int
    {
        if ($duration === null || ! preg_match('/^(\d{1,3}):(\d{2})$/', $duration, $m)) {
            return null;
        }

        return ((int) $m[1]) * 60 + (int) $m[2];
    }

    /**
     * 105 -> "01:45" — the same "HH:MM" shape the email itself uses, so a
     * single leg's total is byte-for-byte the figure it always stored.
     */
    private function formatMinutes(?int $minutes): ?string
    {
        return $minutes === null ? null : sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * Re-derive a single offer's itinerary from its own stored
     * raw_email_body — used for display once an offer is already
     * persisted, rather than caching itinerary fields as quote_offers
     * columns. Matches on the same identifying fields the importer
     * dedupes on (type, registration, price); falls back to the first
     * accepted offer found if that fails, since raw_email_body is that
     * offer's own source and should always contain a match.
     *
     * @return array{departure_date: ?string, departure_airport: ?string, arrival_airport: ?string, departure_icao: ?string, arrival_icao: ?string, departure_time: ?string, arrival_time: ?string, pax: ?int, legs: list<array<string, mixed>>, legs_incomplete: bool}|null
     */
    public function findOfferItinerary(
        string $rawBody,
        string $aircraftType,
        ?string $aircraftRegistration,
        float $offeredPrice
    ): ?array {
        return $this->findOffer($rawBody, $aircraftType, $aircraftRegistration, $offeredPrice)['itinerary'] ?? null;
    }

    /**
     * The whole parsed offer (not just its itinerary) that a stored
     * quote_offers row came from — same matching and fallback as
     * findOfferItinerary(), with Avinode's Request ID tried first when
     * the caller has one, since it's the importer's own dedup key.
     *
     * @return array<string, mixed>|null
     */
    public function findOffer(
        string $rawBody,
        string $aircraftType,
        ?string $aircraftRegistration,
        float $offeredPrice,
        ?string $requestId = null
    ): ?array {
        $offers = $this->parse($rawBody)['offers'];

        if ($requestId !== null) {
            foreach ($offers as $offer) {
                if ($offer['avinode_request_id'] === $requestId) {
                    return $offer;
                }
            }
        }

        foreach ($offers as $offer) {
            if ($offer['aircraft_type'] === $aircraftType
                && $offer['aircraft_registration'] === $aircraftRegistration
                && (float) $offer['offered_price'] === $offeredPrice) {
                return $offer;
            }
        }

        return $offers[0] ?? null;
    }

    /**
     * Decode HTML entities (numeric — &#10;, &#13;, &#9; — and named —
     * &amp;, &gt; — all handled by html_entity_decode itself) and collapse
     * line endings, once, up front. Everything downstream — including
     * operator names — is parsed from this normalized text, which is what
     * makes entity decoding apply everywhere without special-casing it per
     * field.
     */
    private function normalize(string $body): string
    {
        $decoded = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return str_replace(["\r\n", "\r"], "\n", $decoded);
    }

    /**
     * Lines between an exact `$start` line and an exact `$end` line
     * (both exclusive), trimmed, blanks dropped. Used for the "Aircraft"
     * section, which is always bounded this way.
     *
     * @return list<string>
     */
    private function extractSection(string $body, string $start, string $end): array
    {
        $pattern = '/^'.preg_quote($start, '/').'[ \t]*$\n(.*?)^'.preg_quote($end, '/').'[ \t]*$/ms';

        if (! preg_match($pattern, $body, $m)) {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode("\n", $m[1])), fn ($line) => $line !== ''));
    }

    /**
     * Parse every line of the "Aircraft" section into its status, price,
     * type, registration and (when present) inline operator. Non-ACCEPTED
     * lines are still parsed (not just skipped) so callers can tell the
     * difference between "this line didn't match the format" and "this
     * line was a decline" if that's ever useful — parse() itself only
     * keeps the ACCEPTED ones.
     *
     * Two shapes appear in real mail:
     *   "ACCEPTED 32,070 EUR Legacy 650 () (Operated by: VistaJet GmbH)"  — floating fleet
     *   "ACCEPTED 33,000 EUR Challenger 604, D-ANGB"                     — tail assigned
     *   "ACCEPTED 99,950 EUR Gulfstream G-280, OE-HWM (Operated by: X)" — tail assigned, sub-operator
     * DECLINED lines often have no price at all.
     *
     * @param  list<string>  $lines
     * @return list<array{status: string, price: ?float, currency: ?string, type: string, registration: ?string, operated_by: ?string}>
     */
    private function parseAircraftLines(array $lines): array
    {
        // Two mutually exclusive shapes for what follows the type name, so
        // they're two branches rather than one pattern with an optional
        // leading space — a floating-fleet line has a space before "()"
        // ("Legacy 650 ()"), but a tail-assigned line has none before its
        // comma ("Challenger 604, D-ANGB").
        $pattern = '/^(?<status>ACCEPTED|DECLINED|UNANSWERED)\s+'
            .'(?:(?<price>[\d,]+)\s+(?<currency>[A-Z]{3})\s+)?'
            .'(?:'
            .'(?<type_a>.+?)\s+\(\)(?:\s*\(Operated by:\s*(?<operated_by>[^)]+)\))?'
            .'|'
            .'(?<type_b>.+?),\s*(?<registration>[^\s()]+)(?:\s*\(Operated by:\s*(?<operated_by_b>[^)]+)\))?'
            .')'
            .'\s*$/';

        $parsed = [];

        foreach ($lines as $line) {
            if (! preg_match($pattern, $line, $m, PREG_UNMATCHED_AS_NULL)) {
                continue;
            }

            $operatedBy = $m['operated_by'] ?? $m['operated_by_b'];

            $parsed[] = [
                'status' => $m['status'],
                'price' => $m['price'] !== null ? $this->parseAmount($m['price']) : null,
                'currency' => $m['currency'],
                'type' => trim($m['type_a'] ?? $m['type_b']),
                'registration' => $m['registration'] !== null ? trim($m['registration']) : null,
                'operated_by' => $operatedBy !== null ? trim($operatedBy) : null,
            ];
        }

        return $parsed;
    }

    /**
     * "32,070" -> 32070.0
     */
    private function parseAmount(string $amount): float
    {
        return (float) str_replace(',', '', $amount);
    }

    /**
     * Fallback operator when neither the aircraft line nor its detail block
     * names one. The "Seller" line is either a bare company name
     * ("VistaJet") or "Person Name, Company Name" ("Vincent Heiliger,
     * Platoon Aviation GmbH & Co. KG") — only the company half is useful
     * here, so the first comma splits person from company when present.
     */
    private function extractSellerOperator(string $body): ?string
    {
        if (! preg_match('/^Seller[ \t]*$\n[ \t]*\n?[ \t]*(.+)$/m', $body, $m)) {
            return null;
        }

        $line = trim($m[1]);

        if ($line === '') {
            return null;
        }

        if (str_contains($line, ',')) {
            [, $company] = explode(',', $line, 2);

            return trim($company);
        }

        return $line;
    }

    /**
     * The client's originally-requested itinerary, always present as a
     * single line directly under an "Itinerary" heading:
     *   "04 Aug 2026 18:00 LFMN Nice, FR - LATI Tirana, AL 4 PAX"
     * one line per leg, in flight order:
     *   "12 Dec 2026 09:00 LROP Bucharest, RO - LRCL Cluj-Napoca, RO 2 PAX"
     *   "13 Dec 2026 11:00 LRCL Cluj-Napoca, RO - LIPB Bolzano, IT 2 PAX"
     *
     * `unparsed` counts lines that start like a leg (with a date) but
     * don't fit the format — e.g. an Outlook-reformatted reply that split
     * each leg over several lines — so the caller can warn instead of
     * returning a short list as if it were complete.
     *
     * @return array{legs: list<array{date: string, time: string, departure_airport: string, arrival_airport: string, departure_icao: string, arrival_icao: string, pax: int}>, unparsed: int}
     */
    private function extractRequestedLegs(string $body): array
    {
        $pattern = '/^(?<date>\d{2} \w{3} \d{4})\s+(?<time>\d{2}:\d{2})\s+(?<dep_icao>\S+)\s+(?<dep_city>.+?)\s+-\s+(?<arr_icao>\S+)\s+(?<arr_city>.+?)\s+(?<pax>\d+)\s*PAX\s*$/';

        $legs = [];
        $unparsed = 0;

        foreach ($this->extractSection($body, 'Itinerary', 'Aircraft') as $line) {
            if (preg_match($pattern, $line, $m)) {
                $legs[] = [
                    'date' => $m['date'],
                    'time' => $m['time'],
                    'departure_airport' => trim($m['dep_icao'].' '.$m['dep_city']),
                    'arrival_airport' => trim($m['arr_icao'].' '.$m['arr_city']),
                    'departure_icao' => $m['dep_icao'],
                    'arrival_icao' => $m['arr_icao'],
                    'pax' => (int) $m['pax'],
                ];
            } elseif (preg_match('/^\d{2} \w{3} \d{4}\b/', $line)) {
                $unparsed++;
            }
        }

        return ['legs' => $legs, 'unparsed' => $unparsed];
    }

    /**
     * Each accepted (or, in principle, any) offer can have its own detail
     * block further down the email: a repeated "<type>[, <reg>] <price>
     * <currency>" header line, followed (in any order, with blank lines
     * between) by "Request ID:", "Year of make:", "Max PAX:", an optional
     * standalone "Operated by:" line, and — when the seller quoted a
     * specific schedule — a table with one row per leg, in flight order,
     * each with local and UTC times plus flight time and distance. Not
     * every accepted offer has one of these (a floating-fleet
     * decline-heavy email may have nothing past the Aircraft/Seller
     * sections at all — see sample-1's fixture).
     *
     * `unparsed_rows` counts table rows that start like a leg but don't
     * fit the row format, so the caller can flag the offer's legs as
     * possibly incomplete.
     *
     * @return list<array{type: ?string, registration: ?string, price: ?float, currency: ?string, request_id: string, year_of_make: ?string, max_pax: ?int, operated_by: ?string, legs: list<array<string, mixed>>, unparsed_rows: int}>
     */
    private function extractDetailBlocks(string $body): array
    {
        $lines = explode("\n", $body);
        // Same two-shape distinction as parseAircraftLines()'s pattern: a
        // floating-fleet header repeats the "()" marker ("Legacy 650 ()
        // 32,070 EUR"), a tail-assigned one has a bare comma+registration
        // ("Challenger 604, D-ANGB 33,000 EUR"). Without explicitly
        // matching "()" here it gets swallowed into the lazy type group
        // instead of being dropped, producing "Legacy 650 ()" instead of
        // "Legacy 650" and silently breaking the match against the
        // aircraft-line's type.
        // A price in a non-EUR currency is followed by its conversion:
        // "Gulfstream G-450, N48PL 201,927 USD (approx. 179,790 EUR)".
        $headerPattern = '/^(?<type>.+?)(?:\s*\(\)|,\s*(?<registration>\S+))?\s+(?<price>[\d,]+)\s+(?<currency>[A-Z]{3})(?:\s*\(approx\.[^)]*\))?\s*$/';
        // "22 Oct 2026 KAPC, APC PHKO, KOA 2    16:30 (23:30 UTC) 18:48 (04:48 +1d UTC) 05:18 2073"
        // A time that crosses midnight carries a "+1d" day marker.
        $dayMarker = '(?:\s*[+-]\d+d)?';
        $itineraryRowPattern = '/^(?<date>\d{2} \w{3} \d{4})\s+(?<dep_icao>[A-Z0-9]{3,4}),\s*\S*\s+(?<arr_icao>[A-Z0-9]{3,4}),\s*\S*\s+(?<pax>\d+)\s+'
            .'(?<dep_local>\d{2}:\d{2})'.$dayMarker.'\s*\(\d{2}:\d{2}'.$dayMarker.'\s*UTC\)\s+'
            .'(?<arr_local>\d{2}:\d{2})'.$dayMarker.'\s*\(\d{2}:\d{2}'.$dayMarker.'\s*UTC\)\s+'
            .'(?<duration>\d{1,3}:\d{2})\s+(?<nm>\d+)\s*$/';
        // Anything in the table that starts like a row: date then an
        // airport code with a comma.
        $rowStartPattern = '/^\d{2} \w{3} \d{4}\s+[A-Z0-9]{3,4},/';

        $requestIdIndexes = [];
        foreach ($lines as $i => $line) {
            if (preg_match('/^Request ID:\s*(\d+)\s*$/', trim($line))) {
                $requestIdIndexes[] = $i;
            }
        }

        $blocks = [];

        foreach ($requestIdIndexes as $n => $index) {
            preg_match('/^Request ID:\s*(?<id>\d+)\s*$/', trim($lines[$index]), $idMatch);

            $block = [
                'type' => null,
                'registration' => null,
                'price' => null,
                'currency' => null,
                'request_id' => $idMatch['id'],
                'year_of_make' => null,
                'max_pax' => null,
                'operated_by' => null,
                'legs' => [],
                'unparsed_rows' => 0,
            ];

            // Scan upward for this block's repeated header line.
            for ($j = $index - 1; $j >= max(0, $index - 15); $j--) {
                $candidate = trim($lines[$j]);

                if ($candidate === '') {
                    continue;
                }

                if (preg_match($headerPattern, $candidate, $hm)) {
                    $block['type'] = trim($hm['type']);
                    $block['registration'] = ($hm['registration'] ?? '') !== '' ? trim($hm['registration']) : null;
                    $block['price'] = $this->parseAmount($hm['price']);
                    $block['currency'] = $hm['currency'];

                    break;
                }
            }

            // Scan downward, stopping at "Created" or the next block's
            // Request ID, collecting whichever detail fields are present.
            $stop = $requestIdIndexes[$n + 1] ?? count($lines);

            for ($j = $index + 1; $j < $stop; $j++) {
                $candidate = trim($lines[$j]);

                if ($candidate === 'Created') {
                    break;
                }

                if (preg_match('/^Year of make:\s*(.+)$/', $candidate, $ym)) {
                    $block['year_of_make'] = trim($ym[1]);
                } elseif (preg_match('/^Max PAX:\s*(\d+)/', $candidate, $pm)) {
                    $block['max_pax'] = (int) $pm[1];
                } elseif (preg_match('/^Operated by:\s*(.+)$/', $candidate, $om)) {
                    $block['operated_by'] = trim($om[1]);
                } elseif (preg_match($itineraryRowPattern, $candidate, $rm)) {
                    $block['legs'][] = [
                        'date' => $rm['date'],
                        'departure_icao' => $rm['dep_icao'],
                        'arrival_icao' => $rm['arr_icao'],
                        'pax' => (int) $rm['pax'],
                        'departure_time' => $rm['dep_local'],
                        'arrival_time' => $rm['arr_local'],
                        'flight_duration' => $rm['duration'],
                        'distance_nm' => (int) $rm['nm'],
                    ];
                } elseif (preg_match($rowStartPattern, $candidate)) {
                    $block['unparsed_rows']++;
                }
            }

            $blocks[] = $block;
        }

        return $blocks;
    }

    /**
     * Match an ACCEPTED aircraft-line entry to its detail block, when it
     * has one. Registration is the strongest signal when present; floating
     * fleet offers (no registration on either side) fall back to matching
     * on type + price, which is enough to disambiguate multiple floating
     * offers of different types or prices in the same email.
     *
     * @param  array{type: string, registration: ?string, price: ?float, currency: ?string}  $line
     * @param  list<array<string, mixed>>  $blocks
     */
    private function matchDetailBlock(array $line, array $blocks): ?array
    {
        foreach ($blocks as $block) {
            if ($block['type'] !== $line['type']) {
                continue;
            }

            if ($line['registration'] !== null || $block['registration'] !== null) {
                if ($block['registration'] === $line['registration']) {
                    return $block;
                }

                continue;
            }

            if ($block['price'] === $line['price']) {
                return $block;
            }
        }

        return null;
    }
}
