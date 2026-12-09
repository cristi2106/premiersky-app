<?php

namespace Tests\Unit;

use App\Services\AvinodeQuoteEmailParser;
use PHPUnit\Framework\TestCase;

/**
 * Multi-leg Avinode emails: every leg comes out, in order, with its own
 * airports, date, local departure time, PAX and flight time. Fixtures are
 * anonymised copies of real emails (tests/fixtures/avinode-emails/legs-*).
 */
class AvinodeQuoteEmailParserLegsTest extends TestCase
{
    private AvinodeQuoteEmailParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new AvinodeQuoteEmailParser();
    }

    private function fixture(string $name): string
    {
        return file_get_contents(__DIR__.'/../fixtures/avinode-emails/'.$name);
    }

    /**
     * [date, from, to, departure time, arrival time, pax, flight time] per leg.
     *
     * @param  list<array<string, mixed>>  $legs
     * @return list<list<mixed>>
     */
    private function legRows(array $legs): array
    {
        return array_map(fn (array $leg) => [
            $leg['date'], $leg['departure_icao'], $leg['arrival_icao'],
            $leg['departure_time'], $leg['arrival_time'], $leg['pax'], $leg['flight_duration'],
        ], $legs);
    }

    public function test_one_leg_email_has_exactly_one_leg_and_the_same_summary_as_before(): void
    {
        $offers = $this->parser->parse($this->fixture('legs-1-one-way.txt'))['offers'];

        $this->assertCount(1, $offers);
        $itinerary = $offers[0]['itinerary'];

        $this->assertSame([
            ['18 Nov 2026', 'LROP', 'LGAV', '16:15', '17:44', 1, '01:29'],
        ], $this->legRows($itinerary['legs']));
        $this->assertFalse($itinerary['legs_incomplete']);

        // The trip summary every existing consumer reads is that one leg.
        $this->assertSame('18 Nov 2026', $itinerary['departure_date']);
        $this->assertSame('LROP Bucharest, RO', $itinerary['departure_airport']);
        $this->assertSame('LGAV Athens (athinai), GR', $itinerary['arrival_airport']);
        $this->assertSame('16:15', $itinerary['departure_time']);
        $this->assertSame('17:44', $itinerary['arrival_time']);
        $this->assertSame(1, $itinerary['pax']);
        $this->assertSame('01:29', $offers[0]['flight_duration']);
        $this->assertSame(411, $offers[0]['distance_nm']);
    }

    public function test_round_trip_gets_both_legs_in_order_for_each_offer(): void
    {
        $offers = $this->parser->parse($this->fixture('legs-2-round-trip-two-offers.txt'))['offers'];

        $this->assertCount(2, $offers);

        $this->assertSame([
            ['04 Nov 2026', 'LROP', 'LSGG', '10:00', '11:24', 6, '02:24'],
            ['05 Nov 2026', 'LSGG', 'LROP', '11:00', '14:13', 6, '02:13'],
        ], $this->legRows($offers[0]['itinerary']['legs']));

        // The second offer's own schedule table, not the first one's.
        $this->assertSame([
            ['04 Nov 2026', 'LROP', 'LSGG', '10:00', '11:30', 6, '02:30'],
            ['05 Nov 2026', 'LSGG', 'LROP', '11:00', '14:20', 6, '02:20'],
        ], $this->legRows($offers[1]['itinerary']['legs']));

        // Totals across both legs.
        $this->assertSame('04:37', $offers[0]['flight_duration']);
        $this->assertSame(1692, $offers[0]['distance_nm']);
        $this->assertSame('04:50', $offers[1]['flight_duration']);

        // Trip summary: first leg's departure, last leg's arrival — back home.
        $itinerary = $offers[0]['itinerary'];
        $this->assertSame('04 Nov 2026', $itinerary['departure_date']);
        $this->assertSame('LROP', $itinerary['departure_icao']);
        $this->assertSame('LROP', $itinerary['arrival_icao']);
        $this->assertSame('10:00', $itinerary['departure_time']);
        $this->assertSame('14:13', $itinerary['arrival_time']);
        $this->assertFalse($itinerary['legs_incomplete']);
    }

    public function test_round_trip_still_parses_with_the_real_emails_crlf_line_endings(): void
    {
        $body = str_replace("\n", "\r\n", $this->fixture('legs-2-round-trip-two-offers.txt'));

        $legs = $this->parser->parse($body)['offers'][0]['itinerary']['legs'];

        $this->assertCount(2, $legs);
        $this->assertSame('LSGG', $legs[1]['departure_icao']);
    }

    public function test_legs_that_do_not_connect_and_cross_midnight_utc(): void
    {
        $offers = $this->parser->parse($this->fixture('legs-2-open-jaw-next-day-utc.txt'))['offers'];

        $this->assertCount(1, $offers);
        $offer = $offers[0];

        // "(approx. 178,000 EUR)" after the price no longer hides the
        // detail block, and "(04:48 +1d UTC)" no longer hides its rows.
        $this->assertSame('900000301', $offer['avinode_request_id']);
        $this->assertSame([
            ['22 Oct 2026', 'KAPC', 'PHKO', '16:30', '18:48', 2, '05:18'],
            ['28 Oct 2026', 'PHNL', 'KSFO', '10:00', '17:54', 2, '04:54'],
        ], $this->legRows($offer['itinerary']['legs']));
        $this->assertSame('10:12', $offer['flight_duration']);
        $this->assertSame(4155, $offer['distance_nm']);
        $this->assertFalse($offer['itinerary']['legs_incomplete']);
    }

    public function test_three_legs_with_per_leg_pax_and_an_operated_by_registration_line(): void
    {
        $offers = $this->parser->parse($this->fixture('legs-3-different-pax-operated-by.txt'))['offers'];

        // "Gulfstream G-280, XX-DDA (Operated by: …)" used to match neither
        // aircraft-line shape, so the whole offer was dropped.
        $this->assertCount(1, $offers);
        $offer = $offers[0];

        $this->assertSame('Gulfstream G-280', $offer['aircraft_type']);
        $this->assertSame('XX-DDA', $offer['aircraft_registration']);
        $this->assertSame('Example Operator D Sub', $offer['operator_name']);

        $this->assertSame([
            ['17 Oct 2026', 'LIML', 'LYTV', '12:00', '13:23', 1, '01:23'],
            ['17 Oct 2026', 'LYTV', 'LROP', '17:30', '19:38', 1, '01:08'],
            ['19 Oct 2026', 'LROP', 'LSZH', '09:00', '10:01', 2, '02:01'],
        ], $this->legRows($offer['itinerary']['legs']));

        $legs = $offer['itinerary']['legs'];
        $this->assertSame('LYTV Tivat, ME', $legs[1]['departure_airport']);
        $this->assertSame('LROP Bucharest, RO', $legs[1]['arrival_airport']);
        $this->assertSame([83, 68, 121], array_column($legs, 'flight_minutes'));
        $this->assertSame([447, 346, 750], array_column($legs, 'distance_nm'));

        $this->assertSame('04:32', $offer['flight_duration']);
        $this->assertSame(1543, $offer['distance_nm']);
        $this->assertFalse($offer['itinerary']['legs_incomplete']);
    }

    public function test_five_legs_for_both_offers_in_the_same_email(): void
    {
        $offers = $this->parser->parse($this->fixture('legs-5-two-offers.txt'))['offers'];

        $this->assertCount(2, $offers);
        $this->assertSame(['Challenger 3500', 'Praetor 600'], array_column($offers, 'aircraft_type'));
        $this->assertSame(['900000501', '900000502'], array_column($offers, 'avinode_request_id'));

        $route = ['LSZH', 'LROP', 'EPWA', 'LEBL', 'LXGB', 'EGKB'];

        foreach ($offers as $offer) {
            $legs = $offer['itinerary']['legs'];

            $this->assertCount(5, $legs);
            $this->assertSame(array_slice($route, 0, 5), array_column($legs, 'departure_icao'));
            $this->assertSame(array_slice($route, 1), array_column($legs, 'arrival_icao'));
            $this->assertSame(
                ['29 Oct 2026', '30 Oct 2026', '31 Oct 2026', '01 Nov 2026', '01 Nov 2026'],
                array_column($legs, 'date')
            );
            $this->assertSame(['16:30', '17:00', '13:00', '11:00', '17:00'], array_column($legs, 'departure_time'));
            $this->assertSame([2, 2, 2, 2, 2], array_column($legs, 'pax'));
            $this->assertFalse($offer['itinerary']['legs_incomplete']);
        }

        $this->assertSame(['02:17', '01:53', '03:04', '01:44', '02:49'], array_column($offers[0]['itinerary']['legs'], 'flight_duration'));
        $this->assertSame(['02:06', '01:45', '02:50', '01:36', '02:36'], array_column($offers[1]['itinerary']['legs'], 'flight_duration'));
        $this->assertSame('11:47', $offers[0]['flight_duration']);
        $this->assertSame('10:53', $offers[1]['flight_duration']);
        $this->assertSame(3663, $offers[0]['distance_nm']);

        // Trip summary spans the whole trip, not leg 1 with leg 5's times.
        $this->assertSame('29 Oct 2026', $offers[0]['itinerary']['departure_date']);
        $this->assertSame('LSZH', $offers[0]['itinerary']['departure_icao']);
        $this->assertSame('EGKB', $offers[0]['itinerary']['arrival_icao']);
        $this->assertSame('16:30', $offers[0]['itinerary']['departure_time']);
        $this->assertSame('18:49', $offers[0]['itinerary']['arrival_time']);
    }

    public function test_an_unreadable_leg_is_flagged_instead_of_silently_dropped(): void
    {
        $offers = $this->parser->parse($this->fixture('legs-3-unreadable-middle-leg.txt'))['offers'];

        $this->assertCount(1, $offers);
        $itinerary = $offers[0]['itinerary'];

        $this->assertTrue($itinerary['legs_incomplete']);

        // What could be read is still there, in order, with the right
        // operator times matched to the right leg.
        $this->assertSame([
            ['17 Oct 2026', 'LIML', 'LYTV', '12:00', '13:23', 1, '01:23'],
            ['19 Oct 2026', 'LROP', 'LSZH', '09:00', '10:01', 2, '02:01'],
        ], $this->legRows($itinerary['legs']));
    }

    public function test_operator_table_that_does_not_line_up_with_the_requested_legs_is_flagged(): void
    {
        // Requested legs all readable, but the operator's table quotes one
        // leg fewer: the missing leg keeps its requested details, and the
        // offer is flagged.
        $body = preg_replace(
            '/^17 Oct 2026 LYTV, TIV LROP, OTP .*$\n/m',
            '',
            $this->fixture('legs-3-different-pax-operated-by.txt')
        );

        $itinerary = $this->parser->parse($body)['offers'][0]['itinerary'];

        $this->assertTrue($itinerary['legs_incomplete']);
        $this->assertSame([
            ['17 Oct 2026', 'LIML', 'LYTV', '12:00', '13:23', 1, '01:23'],
            ['17 Oct 2026', 'LYTV', 'LROP', '17:30', null, 1, null],
            ['19 Oct 2026', 'LROP', 'LSZH', '09:00', '10:01', 2, '02:01'],
        ], $this->legRows($itinerary['legs']));

        // No total when a leg has no time: it would be short.
        $this->assertNull($this->parser->parse($body)['offers'][0]['flight_duration']);
    }

    public function test_operator_rows_in_a_different_order_are_matched_by_route(): void
    {
        // Same three rows, but the table lists the last leg first.
        $fixture = $this->fixture('legs-3-different-pax-operated-by.txt');
        $lastRow = "19 Oct 2026 LROP, OTP LSZH, ZRH 2    09:00 (06:00 UTC) 10:01 (08:01 UTC) 02:01 750\n";
        $body = str_replace($lastRow, '', $fixture);
        $body = str_replace("17 Oct 2026 LIML, LIN LYTV", $lastRow."17 Oct 2026 LIML, LIN LYTV", $body);

        $itinerary = $this->parser->parse($body)['offers'][0]['itinerary'];

        // Legs stay in flight order, each with its own times.
        $this->assertSame([
            ['17 Oct 2026', 'LIML', 'LYTV', '12:00', '13:23', 1, '01:23'],
            ['17 Oct 2026', 'LYTV', 'LROP', '17:30', '19:38', 1, '01:08'],
            ['19 Oct 2026', 'LROP', 'LSZH', '09:00', '10:01', 2, '02:01'],
        ], $this->legRows($itinerary['legs']));
        $this->assertTrue($itinerary['legs_incomplete']);
    }

    public function test_existing_single_leg_fixtures_are_never_flagged(): void
    {
        foreach (glob(__DIR__.'/../fixtures/avinode-emails/sample-*.txt') as $path) {
            foreach ($this->parser->parse(file_get_contents($path))['offers'] as $offer) {
                $this->assertCount(1, $offer['itinerary']['legs'], basename($path));
                $this->assertFalse($offer['itinerary']['legs_incomplete'], basename($path));
            }
        }
    }

    public function test_find_offer_prefers_the_request_id(): void
    {
        $body = $this->fixture('legs-5-two-offers.txt');

        $offer = $this->parser->findOffer($body, 'Challenger 3500', 'XX-EEB', 1.0, '900000502');

        $this->assertSame('Praetor 600', $offer['aircraft_type']);
    }
}
