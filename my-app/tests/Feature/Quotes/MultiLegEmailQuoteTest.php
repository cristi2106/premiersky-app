<?php

namespace Tests\Feature\Quotes;

use App\Models\AircraftSpeedReference;
use App\Models\Airport;
use App\Models\Client;
use App\Models\Contract;
use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Services\QuoteEmailSearcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Mockery;
use Tests\TestCase;

/**
 * Multi-leg Avinode trips end to end: pulled by trip ID, every leg reaches
 * the Schedule card, the quote PDF's Itinerary table (with a total flight
 * time) and a generated contract. The mailbox is mocked; the emails are
 * anonymised fixtures (tests/fixtures/avinode-emails/legs-*).
 */
class MultiLegEmailQuoteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    private function fixture(string $name): string
    {
        return file_get_contents(__DIR__.'/../../fixtures/avinode-emails/'.$name);
    }

    private function pull(string $tripId, string $fixture)
    {
        $mock = Mockery::mock(QuoteEmailSearcher::class);
        $mock->shouldReceive('search')->once()->with($tripId)->andReturn([
            'emails' => [['from' => 'Avinode', 'subject' => 'Accepted', 'date' => null, 'body' => $this->fixture($fixture)]],
            'total_matches' => 1,
            'truncated' => false,
            'search_scope' => 'subject',
        ]);
        $this->app->instance(QuoteEmailSearcher::class, $mock);

        return $this->get(route('quotes.index', ['trip_id' => $tripId]));
    }

    private function emailQuote(string $fixture, array $offer): QuoteOffer
    {
        $quoteRequest = QuoteRequest::create([
            'avinode_trip_id' => 'TRIPX',
            'status' => 'offers_received',
            'client_id' => Client::create(['company_name' => 'Acme'])->id,
        ]);

        return QuoteOffer::create(array_merge([
            'quote_request_id' => $quoteRequest->id,
            'operator_name' => 'Example Operator',
            'offered_currency' => 'EUR',
            'raw_email_body' => $this->fixture($fixture),
            'selected' => true,
            'source' => 'email',
        ], $offer));
    }

    /** @return array{0: array, 1: string} view data + rendered HTML */
    private function pdf(QuoteRequest $quoteRequest): array
    {
        $captured = null;
        View::creator('quotes.pdf', function ($view) use (&$captured) {
            $captured = $view->getData();
        });

        $this->get(route('quote-requests.pdf', $quoteRequest->id))->assertOk();

        return [$captured, view('quotes.pdf', $captured)->render()];
    }

    public function test_pulling_a_five_leg_trip_imports_both_offers_and_shows_every_leg(): void
    {
        $response = $this->pull('TRIP05', 'legs-5-two-offers.txt');

        $this->assertSame(2, QuoteOffer::count());
        $this->assertSame(
            ['10:53', '11:47'],
            QuoteOffer::orderBy('offered_price')->pluck('flight_duration')->all()
        );

        $response->assertInertia(fn ($page) => $page
            ->where('quoteRequest.legs_warning', false)
            ->has('quoteRequest.schedule.legs', 5)
            ->where('quoteRequest.schedule.legs.0.departure_icao', 'LSZH')
            ->where('quoteRequest.schedule.legs.4.arrival_icao', 'EGKB')
            ->where('quoteRequest.schedule.departure_icao', 'LSZH')
            ->where('quoteRequest.schedule.arrival_icao', 'EGKB')
            ->has('offers.0.itinerary.legs', 5)
            ->has('offers.1.itinerary.legs', 5)
        );
    }

    public function test_an_email_with_an_unreadable_leg_shows_the_warning(): void
    {
        $this->pull('TRIP06', 'legs-3-unreadable-middle-leg.txt')
            ->assertInertia(fn ($page) => $page->where('quoteRequest.legs_warning', true));
    }

    public function test_a_single_leg_trip_has_no_warning_and_one_leg(): void
    {
        $this->pull('TRIP01', 'legs-1-one-way.txt')
            ->assertInertia(fn ($page) => $page
                ->where('quoteRequest.legs_warning', false)
                ->has('quoteRequest.schedule.legs', 1)
                ->where('quoteRequest.schedule.departure_icao', 'LROP')
                ->where('quoteRequest.schedule.arrival_icao', 'LGAV')
            );
    }

    public function test_pdf_itinerary_lists_every_leg_with_its_flight_time_and_the_total(): void
    {
        $offer = $this->emailQuote('legs-3-different-pax-operated-by.txt', [
            'aircraft_type' => 'Gulfstream G-280', 'aircraft_registration' => 'XX-DDA',
            'offered_price' => 56000, 'operator_price' => 56000, 'flight_duration' => '04:32',
        ]);

        [$data, $html] = $this->pdf($offer->quoteRequest);

        $this->assertCount(3, $data['itineraryLegs']);
        $this->assertSame(['17 Oct 2026', '17 Oct 2026', '19 Oct 2026'], array_column($data['itineraryLegs'], 'date'));
        $this->assertSame(['12:00', '17:30', '09:00'], array_column($data['itineraryLegs'], 'departure_time'));
        $this->assertSame([1, 1, 2], array_column($data['itineraryLegs'], 'pax'));
        $this->assertSame([83, 68, 121], array_column($data['itineraryLegs'], 'flight_duration_minutes'));
        $this->assertSame(272, $data['totalFlightMinutes']);

        $this->assertStringContainsString('Total flight time', $html);
        $this->assertStringContainsString('4h 32m', $html);
        $this->assertStringContainsString('1h 23m', $html);
        $this->assertStringContainsString('2h 01m', $html);
    }

    public function test_pdf_for_a_single_leg_email_is_unchanged_and_has_no_total_row(): void
    {
        $offer = $this->emailQuote('legs-1-one-way.txt', [
            'aircraft_type' => 'Global Express XRS', 'aircraft_registration' => 'XX-AAA',
            'offered_price' => 41000, 'operator_price' => 41000, 'flight_duration' => '01:29',
        ]);

        [$data, $html] = $this->pdf($offer->quoteRequest);

        $this->assertCount(1, $data['itineraryLegs']);
        $this->assertSame(89, $data['itineraryLegs'][0]['flight_duration_minutes']);
        $this->assertNull($data['totalFlightMinutes']);
        $this->assertStringNotContainsString('Total flight time', $html);
    }

    public function test_generating_a_contract_creates_every_leg_in_order(): void
    {
        foreach ([
            ['LIML', 'LIN', 'Milan Linate', 'Europe/Rome', 45.45, 9.28],
            ['LYTV', 'TIV', 'Tivat', 'Europe/Podgorica', 42.40, 18.72],
            ['LROP', 'OTP', 'Henri Coandă International', 'Europe/Bucharest', 44.57, 26.08],
            ['LSZH', 'ZRH', 'Zurich', 'Europe/Zurich', 47.46, 8.55],
        ] as [$icao, $iata, $name, $tz, $lat, $lon]) {
            Airport::create([
                'name' => $name, 'icao_code' => $icao, 'iata_code' => $iata, 'country' => 'X',
                'latitude' => $lat, 'longitude' => $lon, 'timezone' => $tz,
            ]);
        }
        AircraftSpeedReference::create(['type_name' => 'Gulfstream G-280', 'cruise_speed_knots' => 460]);

        $offer = $this->emailQuote('legs-3-different-pax-operated-by.txt', [
            'aircraft_type' => 'Gulfstream G-280', 'aircraft_registration' => 'XX-DDA',
            'offered_price' => 56000, 'operator_price' => 56000,
        ]);

        $this->post(route('quote-offers.generate-contract', $offer))->assertRedirect();

        $legs = Contract::latest('id')->firstOrFail()->legs()->with(['departureAirport', 'arrivalAirport'])->orderBy('leg_number')->get();

        $this->assertCount(3, $legs);
        $this->assertSame(['LIML', 'LYTV', 'LROP'], $legs->pluck('departureAirport.icao_code')->all());
        $this->assertSame(['LYTV', 'LROP', 'LSZH'], $legs->pluck('arrivalAirport.icao_code')->all());
        $this->assertSame(['2026-10-17', '2026-10-17', '2026-10-19'], $legs->map(fn ($leg) => $leg->flight_date->format('Y-m-d'))->all());
        $this->assertSame(['12:00', '17:30', '09:00'], $legs->map(fn ($leg) => substr($leg->departure_time, 0, 5))->all());
        $this->assertSame([1, 1, 2], $legs->pluck('pax')->map(fn ($pax) => (int) $pax)->all());
        // Calculated per leg, as for any contract.
        $this->assertTrue($legs->every(fn ($leg) => $leg->flight_duration_minutes > 0));
    }

    public function test_reparse_command_lists_changes_and_writes_only_with_apply(): void
    {
        // As an older import stored it: the last leg's time and distance.
        $offer = $this->emailQuote('legs-3-different-pax-operated-by.txt', [
            'aircraft_type' => 'Gulfstream G-280', 'aircraft_registration' => 'XX-DDA',
            'avinode_request_id' => '900000401',
            'offered_price' => 56000, 'operator_price' => 56000, 'final_price' => 60000,
            'flight_duration' => '02:01', 'distance_nm' => 750,
        ]);

        $this->artisan('quotes:reparse-legs')
            ->expectsOutputToContain('LIML-LYTV > LYTV-LROP > LROP-LSZH')
            ->expectsOutputToContain('1 offer(s) would be updated')
            ->assertSuccessful();

        $offer->refresh();
        $this->assertSame('02:01', $offer->flight_duration);
        $this->assertSame(750, (int) $offer->distance_nm);

        $this->artisan('quotes:reparse-legs --apply')
            ->expectsOutputToContain('1 offer(s) updated')
            ->assertSuccessful();

        $offer->refresh();
        $this->assertSame('04:32', $offer->flight_duration);
        $this->assertSame(1543, (int) $offer->distance_nm);
        // Nothing else touched.
        $this->assertSame('60000.00', $offer->final_price);
        $this->assertSame('56000.00', $offer->offered_price);
    }

    public function test_reparse_command_lists_accepted_offers_that_were_never_imported(): void
    {
        // Only one of the email's two offers is on file.
        $this->emailQuote('legs-5-two-offers.txt', [
            'aircraft_type' => 'Challenger 3500', 'aircraft_registration' => 'XX-EEB',
            'avinode_request_id' => '900000501',
            'offered_price' => 120000, 'operator_price' => 120000, 'flight_duration' => '11:47', 'distance_nm' => 3663,
        ]);

        $this->artisan('quotes:reparse-legs')
            ->expectsOutputToContain('never imported')
            ->expectsOutputToContain('Praetor 600')
            ->assertSuccessful();
    }
}
