<?php

namespace App\Services;

use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\QuoteRequestLeg;
use Carbon\CarbonImmutable;

/**
 * The trip summary the Quotes list shows, searches and filters on: first
 * flight date, first departure, last arrival, number of legs, and every
 * airport's code and name/city as one searchable string.
 *
 * A manual quote's comes from its quote_request_legs; an email quote's
 * from the same parsed itinerary its Schedule card shows (see
 * TripScheduleResolver). Stored on quote_requests by refresh() so the list
 * can filter and page in the database; compute() alone is used to show a
 * row that hasn't been stored yet.
 */
class QuoteRouteSummary
{
    public function __construct(
        private readonly AvinodeQuoteEmailParser $parser,
        private readonly TripScheduleResolver $scheduleResolver,
    ) {
    }

    /**
     * @return array{first_flight_date: ?string, route_departure_icao: ?string, route_arrival_icao: ?string, leg_count: int, route_search: ?string}
     */
    public function compute(QuoteRequest $quoteRequest): array
    {
        $quoteRequest->loadMissing(['legs.departureAirport', 'legs.arrivalAirport']);

        if ($quoteRequest->legs->isNotEmpty()) {
            return $this->fromManualLegs($quoteRequest);
        }

        return $this->fromEmailOffers($quoteRequest);
    }

    /**
     * Compute and store. Returns whether anything changed.
     */
    public function refresh(QuoteRequest $quoteRequest): bool
    {
        $quoteRequest->fill($this->compute($quoteRequest));

        if (! $quoteRequest->isDirty()) {
            return false;
        }

        // A derived summary, not an edit: don't bump updated_at, which
        // QuoteController::resolveQuoteRequest() uses as a tie-break.
        $quoteRequest->timestamps = false;
        $quoteRequest->save();
        $quoteRequest->timestamps = true;

        return true;
    }

    private function fromManualLegs(QuoteRequest $quoteRequest): array
    {
        $legs = $quoteRequest->legs;
        $airports = $legs->flatMap(fn (QuoteRequestLeg $leg) => [$leg->departureAirport, $leg->arrivalAirport])->filter();

        return [
            'first_flight_date' => $legs->first()->flight_date?->format('Y-m-d'),
            'route_departure_icao' => $legs->first()->departureAirport?->icao_code,
            'route_arrival_icao' => $legs->last()->arrivalAirport?->icao_code,
            'leg_count' => $legs->count(),
            'route_search' => $this->searchText($airports->map(
                fn ($airport) => trim($airport->icao_code.' '.$airport->iata_code.' '.$airport->name.' '.$airport->country)
            )->all()),
        ];
    }

    private function fromEmailOffers(QuoteRequest $quoteRequest): array
    {
        $offers = $quoteRequest->offers()
            ->where('source', 'email')
            ->orderBy('offered_price')
            ->get()
            ->map(fn (QuoteOffer $offer) => [
                'itinerary' => $this->parser->findOfferItinerary(
                    (string) $offer->raw_email_body,
                    $offer->aircraft_type,
                    $offer->aircraft_registration,
                    (float) ($offer->operator_price ?? $offer->offered_price)
                ),
            ])
            ->all();

        $legs = $this->scheduleResolver->resolve($offers)['legs'] ?? [];

        if ($legs === []) {
            return [
                'first_flight_date' => null,
                'route_departure_icao' => null,
                'route_arrival_icao' => null,
                'leg_count' => 0,
                'route_search' => null,
            ];
        }

        $last = $legs[count($legs) - 1];

        return [
            'first_flight_date' => $this->parseDate($legs[0]['date']),
            'route_departure_icao' => $legs[0]['departure_icao'],
            'route_arrival_icao' => $last['arrival_icao'],
            'leg_count' => count($legs),
            // "LROP Bucharest, RO" — the email's own code + city text.
            'route_search' => $this->searchText(array_merge(
                array_column($legs, 'departure_airport'),
                array_column($legs, 'arrival_airport'),
            )),
        ];
    }

    /**
     * @param  list<?string>  $parts
     */
    private function searchText(array $parts): ?string
    {
        $unique = array_values(array_unique(array_filter($parts)));

        return $unique === [] ? null : mb_substr(implode(' | ', $unique), 0, 1000);
    }

    /**
     * "12 Dec 2026" -> "2026-12-12".
     */
    private function parseDate(?string $date): ?string
    {
        if ($date === null) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('!d M Y', $date)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
