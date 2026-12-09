<?php

namespace Tests\Feature\Quotes;

use App\Models\AircraftSpeedReference;
use App\Models\Airport;
use App\Models\Client;
use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\Tail;
use App\Models\User;
use App\Services\QuoteEmailSearcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * The Quotes list at /quotes: server-side paging (20 a page), search,
 * status and date filters that survive paging, the derived Draft / Sent /
 * Converted status, and the stored route summary behind route search and
 * the date filter.
 */
class QuoteListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());

        $mock = Mockery::mock(QuoteEmailSearcher::class);
        $mock->shouldNotReceive('search');
        $this->app->instance(QuoteEmailSearcher::class, $mock);
    }

    private function fixture(string $name): string
    {
        return file_get_contents(__DIR__.'/../../fixtures/avinode-emails/'.$name);
    }

    private function quote(array $attributes = []): QuoteRequest
    {
        static $n = 0;
        $n++;

        return QuoteRequest::create(array_merge([
            'avinode_trip_id' => 'TRIP'.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'status' => 'pending',
        ], $attributes));
    }

    private function withSummary(QuoteRequest $quote, string $date, string $from, string $to, int $legs = 1, string $search = ''): QuoteRequest
    {
        $quote->forceFill([
            'first_flight_date' => $date,
            'route_departure_icao' => $from,
            'route_arrival_icao' => $to,
            'leg_count' => $legs,
            'route_search' => $search ?: "{$from} | {$to}",
        ])->save();

        return $quote;
    }

    private function listIds(array $query = []): array
    {
        $ids = null;

        $this->get(route('quotes.index', $query))
            ->assertOk()
            ->assertInertia(function ($page) use (&$ids) {
                $page->component('Quotes/List');
                $ids = array_column($page->toArray()['props']['quotes']['data'], 'id');
            });

        return $ids;
    }

    public function test_twenty_per_page_newest_first_with_page_in_the_url(): void
    {
        $quotes = collect(range(1, 45))->map(function (int $i) {
            $quote = $this->quote();
            $quote->forceFill(['created_at' => now()->subMinutes(100 - $i)])->save();

            return $quote;
        });

        $this->get(route('quotes.index', ['page' => 2]))
            ->assertInertia(fn ($page) => $page
                ->component('Quotes/List')
                ->has('quotes.data', 20)
                ->where('quotes.current_page', 2)
                ->where('quotes.from', 21)
                ->where('quotes.to', 40)
                ->where('quotes.total', 45)
                ->where('quotes.last_page', 3)
                // Newest first: the 21st newest is the 25th created.
                ->where('quotes.data.0.id', $quotes[24]->id)
            );

        $this->assertCount(5, $this->listIds(['page' => 3]));
    }

    public function test_search_and_filters_are_kept_in_page_links(): void
    {
        $acme = Client::create(['company_name' => 'Acme Charter']);

        foreach (range(1, 25) as $i) {
            $this->quote(['client_id' => $acme->id]);
        }
        $this->quote();

        $this->get(route('quotes.index', ['search' => 'acme', 'status' => 'draft']))
            ->assertInertia(fn ($page) => $page
                ->where('quotes.total', 25)
                ->where('filters.search', 'acme')
                ->where('filters.status', 'draft')
                ->where('quotes.next_page_url', fn ($url) => str_contains($url, 'search=acme') && str_contains($url, 'status=draft') && str_contains($url, 'page=2'))
            );
    }

    public function test_search_by_trip_id_quote_ref_client_and_airport(): void
    {
        $byTrip = $this->quote(['avinode_trip_id' => 'PJ356H']);
        $byRef = $this->quote(['quotation_reference' => 'Q-2026-11-007']);
        $byClient = $this->quote(['client_id' => Client::create(['company_name' => 'Nordic Holdings'])->id]);
        $byManualRef = $this->quote(['avinode_trip_id' => null, 'reference_label' => 'MANUAL-2026-12-01-01']);
        $byAirport = $this->withSummary($this->quote(), '2026-10-17', 'LIML', 'LSZH', 3, 'LIML Milan, IT | LYTV Tivat, ME | LSZH Zurich, CH');

        $this->assertSame([$byTrip->id], $this->listIds(['search' => 'pj356']));
        $this->assertSame([$byRef->id], $this->listIds(['search' => 'Q-2026-11']));
        $this->assertSame([$byClient->id], $this->listIds(['search' => 'nordic']));
        $this->assertSame([$byManualRef->id], $this->listIds(['search' => 'MANUAL-2026-12']));
        $this->assertSame([$byAirport->id], $this->listIds(['search' => 'LYTV']));
        $this->assertSame([$byAirport->id], $this->listIds(['search' => 'tivat']));
        $this->assertSame([], $this->listIds(['search' => '100%']));
    }

    public function test_status_is_draft_sent_or_converted_and_filterable(): void
    {
        $draft = $this->quote();
        $sentBefore = $this->quote(['quotation_reference' => 'Q-OLD-1']); // from before pdf_generated_at
        $sent = $this->quote();
        $sent->forceFill(['pdf_generated_at' => now()])->save();
        $converted = $this->quote(['quotation_reference' => 'Q-OLD-2']);
        $converted->forceFill(['converted_at' => now()])->save();

        $this->get(route('quotes.index'))->assertInertia(function ($page) use ($draft, $sentBefore, $sent, $converted) {
            $statuses = array_column($page->toArray()['props']['quotes']['data'], 'status', 'id');

            $this->assertSame('draft', $statuses[$draft->id]);
            $this->assertSame('sent', $statuses[$sentBefore->id]);
            $this->assertSame('sent', $statuses[$sent->id]);
            $this->assertSame('converted', $statuses[$converted->id]);
        });

        $this->assertSame([$draft->id], $this->listIds(['status' => 'draft']));
        $this->assertEqualsCanonicalizing([$sentBefore->id, $sent->id], $this->listIds(['status' => 'sent']));
        $this->assertSame([$converted->id], $this->listIds(['status' => 'converted']));

        $this->get(route('quotes.index', ['status' => 'bogus']))->assertSessionHasErrors('status');
    }

    public function test_date_range_filters_on_the_first_flight_date(): void
    {
        $october = $this->withSummary($this->quote(), '2026-10-17', 'LIML', 'LSZH');
        $november = $this->withSummary($this->quote(), '2026-11-04', 'LROP', 'LROP', 2);
        $this->quote(); // no flight date yet

        $this->assertSame([$october->id], $this->listIds(['from' => '2026-10-01', 'to' => '2026-10-31']));
        $this->assertSame([$november->id], $this->listIds(['from' => '2026-11-01']));
        $this->assertSame([$october->id], $this->listIds(['to' => '2026-10-17']));
    }

    public function test_row_shows_route_with_extra_legs_and_hides_internal_prices(): void
    {
        $client = Client::create(['company_name' => 'Acme Charter']);
        $quote = $this->withSummary($this->quote(['client_id' => $client->id]), '2026-10-29', 'LSZH', 'EGKB', 5);
        QuoteOffer::create([
            'quote_request_id' => $quote->id, 'operator_name' => 'Secret Operator', 'aircraft_type' => 'Praetor 600',
            'offered_price' => 106000, 'operator_price' => 106000, 'final_price' => 115000,
            'commission_type' => 'fixed', 'commission_value' => 9000,
            'offered_currency' => 'EUR', 'raw_email_body' => '', 'selected' => true, 'source' => 'email',
        ]);

        $response = $this->get(route('quotes.index'));

        $response->assertInertia(fn ($page) => $page
            ->where('quotes.data.0.client_name', 'Acme Charter')
            ->where('quotes.data.0.departure_icao', 'LSZH')
            ->where('quotes.data.0.arrival_icao', 'EGKB')
            ->where('quotes.data.0.extra_legs', 4)
            ->where('quotes.data.0.first_flight_date', '29 Oct 2026')
            ->where('quotes.data.0.offers_count', 1)
            ->where('quotes.data.0.can_download_pdf', true)
        );

        $props = json_encode($response->viewData('page')['props']['quotes']);
        foreach (['106000', '115000', '9000', 'Secret Operator', 'commission', 'operator_price'] as $internal) {
            $this->assertStringNotContainsString($internal, $props);
        }
    }

    public function test_pdf_download_is_only_offered_when_the_pdf_can_be_made(): void
    {
        $noClient = $this->quote();
        QuoteOffer::create([
            'quote_request_id' => $noClient->id, 'operator_name' => 'X', 'aircraft_type' => 'Y',
            'offered_price' => 1000, 'offered_currency' => 'EUR', 'raw_email_body' => '', 'selected' => true,
        ]);
        $unpriced = $this->quote(['client_id' => Client::create(['company_name' => 'A'])->id]);
        QuoteOffer::create([
            'quote_request_id' => $unpriced->id, 'operator_name' => 'X', 'aircraft_type' => 'Y',
            'offered_price' => null, 'offered_currency' => null, 'raw_email_body' => '', 'selected' => true,
        ]);
        $nothingSelected = $this->quote(['client_id' => Client::create(['company_name' => 'B'])->id]);

        $this->get(route('quotes.index'))->assertInertia(function ($page) use ($noClient, $unpriced, $nothingSelected) {
            $can = array_column($page->toArray()['props']['quotes']['data'], 'can_download_pdf', 'id');

            $this->assertFalse($can[$noClient->id]);
            $this->assertFalse($can[$unpriced->id]);
            $this->assertFalse($can[$nothingSelected->id]);
        });
    }

    public function test_a_quote_opens_at_its_own_url(): void
    {
        $quote = $this->quote(['avinode_trip_id' => null, 'reference_label' => 'MANUAL-X']);

        $this->get(route('quotes.show', $quote))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Quotes/Index')
                ->where('quoteRequest.id', $quote->id)
                ->missing('history')
            );
    }

    public function test_deleting_from_the_list_returns_to_the_same_page(): void
    {
        $quote = $this->quote();
        $listUrl = route('quotes.index', ['page' => 2, 'search' => 'trip']);

        $this->from($listUrl)
            ->delete(route('quote-requests.destroy', $quote))
            ->assertRedirect($listUrl);

        $this->assertModelMissing($quote);
    }

    public function test_pulling_a_trip_stores_its_route_summary(): void
    {
        $mock = Mockery::mock(QuoteEmailSearcher::class);
        $mock->shouldReceive('search')->once()->andReturn([
            'emails' => [['from' => 'Avinode', 'subject' => 'Accepted', 'date' => null, 'body' => $this->fixture('legs-3-different-pax-operated-by.txt')]],
            'total_matches' => 1, 'truncated' => false, 'search_scope' => 'subject',
        ]);
        $this->app->instance(QuoteEmailSearcher::class, $mock);

        $this->get(route('quotes.index', ['trip_id' => 'TRIP04']))->assertOk();

        $quote = QuoteRequest::where('avinode_trip_id', 'TRIP04')->firstOrFail();
        $this->assertSame('2026-10-17', $quote->first_flight_date->format('Y-m-d'));
        $this->assertSame('LIML', $quote->route_departure_icao);
        $this->assertSame('LSZH', $quote->route_arrival_icao);
        $this->assertSame(3, $quote->leg_count);
        $this->assertStringContainsString('LYTV Tivat, ME', $quote->route_search);
    }

    public function test_creating_a_manual_quote_stores_its_route_summary(): void
    {
        $otp = Airport::create(['name' => 'Henri Coandă International', 'icao_code' => 'LROP', 'iata_code' => 'OTP', 'country' => 'Romania', 'latitude' => 44.57, 'longitude' => 26.08, 'timezone' => 'Europe/Bucharest']);
        $vie = Airport::create(['name' => 'Vienna International', 'icao_code' => 'LOWW', 'iata_code' => 'VIE', 'country' => 'Austria', 'latitude' => 48.11, 'longitude' => 16.57, 'timezone' => 'Europe/Vienna']);
        $tail = Tail::create([
            'tail' => 'YR-TST', 'operator' => 'Op', 'category' => 'Light Jet', 'year_of_make' => 2015, 'max_pax' => 7,
            'aircraft_speed_reference_id' => AircraftSpeedReference::create(['type_name' => 'Citation CJ3', 'cruise_speed_knots' => 400])->id,
        ]);

        $this->post(route('quote-requests.store'), [
            'client_id' => Client::create(['company_name' => 'Acme'])->id,
            'tail_id' => $tail->id,
            'reference_label' => '',
            'legs' => [
                ['departure_airport_id' => $otp->id, 'arrival_airport_id' => $vie->id, 'flight_date' => '2026-12-20', 'departure_time' => '09:00', 'pax' => 2],
                ['departure_airport_id' => $vie->id, 'arrival_airport_id' => $otp->id, 'flight_date' => '2026-12-22', 'departure_time' => '17:00', 'pax' => 2],
            ],
        ])->assertRedirect();

        $quote = QuoteRequest::whereNull('avinode_trip_id')->latest('id')->firstOrFail();
        $this->assertSame('2026-12-20', $quote->first_flight_date->format('Y-m-d'));
        $this->assertSame(['LROP', 'LROP', 2], [$quote->route_departure_icao, $quote->route_arrival_icao, $quote->leg_count]);
        $this->assertStringContainsString('Vienna', $quote->route_search);

        $this->get(route('quotes.index', ['search' => 'vienna']))
            ->assertInertia(fn ($page) => $page->where('quotes.data.0.id', $quote->id)->where('quotes.data.0.extra_legs', 1));
    }

    public function test_generating_the_pdf_marks_the_quote_sent(): void
    {
        $quote = $this->quote(['client_id' => Client::create(['company_name' => 'Acme'])->id]);
        QuoteOffer::create([
            'quote_request_id' => $quote->id, 'operator_name' => 'X', 'aircraft_type' => 'Praetor 600',
            'offered_price' => 1000, 'operator_price' => 1000, 'offered_currency' => 'EUR',
            'raw_email_body' => $this->fixture('legs-1-one-way.txt'), 'selected' => true, 'source' => 'email',
        ]);

        $this->assertSame('draft', $quote->fresh()->listStatus());

        $this->get(route('quote-requests.pdf', $quote))->assertOk();

        $this->assertNotNull($quote->fresh()->pdf_generated_at);
        $this->assertSame('sent', $quote->fresh()->listStatus());
    }

    public function test_generating_a_contract_marks_the_quote_converted(): void
    {
        $quote = $this->quote(['client_id' => Client::create(['company_name' => 'Acme'])->id]);
        $offer = QuoteOffer::create([
            'quote_request_id' => $quote->id, 'operator_name' => 'X', 'aircraft_type' => 'Global Express XRS',
            'aircraft_registration' => 'XX-AAA', 'offered_price' => 41000, 'operator_price' => 41000, 'offered_currency' => 'EUR',
            'raw_email_body' => $this->fixture('legs-1-one-way.txt'), 'source' => 'email',
        ]);

        $this->post(route('quote-offers.generate-contract', $offer))->assertRedirect();

        $this->assertNotNull($quote->fresh()->converted_at);
        $this->assertSame([$quote->id], $this->listIds(['status' => 'converted']));
    }

    public function test_backfill_command_lists_then_writes_only_with_apply(): void
    {
        $quote = $this->quote();
        QuoteOffer::create([
            'quote_request_id' => $quote->id, 'operator_name' => 'X', 'aircraft_type' => 'Gulfstream G-280',
            'aircraft_registration' => 'XX-DDA', 'offered_price' => 56000, 'operator_price' => 56000, 'offered_currency' => 'EUR',
            'raw_email_body' => $this->fixture('legs-3-different-pax-operated-by.txt'), 'source' => 'email',
        ]);
        $updatedAt = $quote->fresh()->updated_at;

        $this->artisan('quotes:backfill-route-summary')
            ->expectsOutputToContain('LIML -> LSZH')
            ->expectsOutputToContain('1 quote(s) would be updated')
            ->assertSuccessful();
        $this->assertNull($quote->fresh()->leg_count);

        $this->artisan('quotes:backfill-route-summary --apply')
            ->expectsOutputToContain('1 quote(s) updated')
            ->assertSuccessful();

        $quote->refresh();
        $this->assertSame(3, $quote->leg_count);
        $this->assertSame('2026-10-17', $quote->first_flight_date->format('Y-m-d'));
        $this->assertEquals($updatedAt, $quote->updated_at);

        $this->artisan('quotes:backfill-route-summary')
            ->expectsOutputToContain('already has an up-to-date route summary')
            ->assertSuccessful();
    }
}
