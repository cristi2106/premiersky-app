<?php

namespace Tests\Feature;

use App\Console\Commands\BackfillTrips;
use App\Models\Airport;
use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractLeg;
use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\Trip;
use App\Models\User;
use App\Services\QuoteEmailSearcher;
use App\Services\TripCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * The internal Trip ID ("K7QX") shared by a trip's quotes ("K7QX-Q1") and
 * contracts ("K7QX-C").
 */
class TripIdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    /** Hands out the given raw codes in order, for predictable Trip IDs. */
    private function useCodes(string ...$codes): void
    {
        $this->app->instance(TripCode::class, new TripCode(function () use (&$codes) {
            return array_shift($codes) ?? throw new RuntimeException('Ran out of test codes.');
        }));
    }

    private function mockSearcher(int $times = 0): void
    {
        $mock = Mockery::mock(QuoteEmailSearcher::class);
        $mock->shouldReceive('search')->times($times)->andReturn([
            'emails' => [], 'total_matches' => 0, 'truncated' => false, 'search_scope' => 'subject',
        ]);
        $this->app->instance(QuoteEmailSearcher::class, $mock);
    }

    private function client(string $name = 'Acme'): Client
    {
        return Client::create(['company_name' => $name]);
    }

    private function contractData(array $extra = []): array
    {
        return array_merge([
            'client_id' => $this->client()->id,
            'price' => 1000, 'currency' => 'EUR', 'vat_percentage' => 0, 'status' => 'draft',
        ], $extra);
    }

    public function test_codes_are_four_characters_unique_and_never_use_confusable_characters(): void
    {
        $codes = new TripCode;

        for ($i = 0; $i < 3000; $i++) {
            $code = $codes->candidate();
            $this->assertMatchesRegularExpression('/^[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{4}$/', $code);
            $this->assertDoesNotMatchRegularExpression('/[0O1IL]/', $code);
        }

        $trips = collect(range(1, 60))->map(fn () => QuoteRequest::create(['avinode_trip_id' => null])->trip->code);
        $this->assertCount(60, $trips->unique());
    }

    public function test_codes_containing_a_rude_word_are_skipped(): void
    {
        $this->assertFalse(TripCode::isAllowed('FUCK'));
        $this->assertFalse(TripCode::isAllowed('XASS'));
        $this->assertFalse(TripCode::isAllowed('A0BC'), 'contains an excluded character');
        $this->assertTrue(TripCode::isAllowed('K7QX'));

        $this->useCodes('CUNT', 'ZSEX', 'K7QX');
        $this->assertSame('K7QX', Trip::open()->code);
    }

    public function test_a_code_already_taken_is_regenerated_even_if_its_trip_was_deleted(): void
    {
        Trip::create(['code' => 'AAAA']);
        Trip::create(['code' => 'BBBB'])->delete();

        $this->useCodes('AAAA', 'BBBB', 'CCCC');

        $this->assertSame('CCCC', Trip::open()->code);
        $this->assertSame(1, Trip::onlyTrashed()->count(), 'trips are only soft-deleted');
    }

    public function test_a_collision_caught_by_the_unique_index_is_retried(): void
    {
        // Another request inserts "RACE" between our "is it free?" check and our insert.
        Trip::creating(function (Trip $trip) {
            if ($trip->code === 'RACE' && ! Trip::withTrashed()->where('code', 'RACE')->exists()) {
                DB::table('trips')->insert(['code' => 'RACE', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->useCodes('RACE', 'SAFE');

        // The simulated competing row lives inside the failed attempt's
        // savepoint, so it rolls back with it; what matters is the retry.
        DB::transaction(fn () => $this->assertSame('SAFE', Trip::open()->code));
        $this->assertSame(['SAFE'], Trip::pluck('code')->all());
    }

    public function test_it_gives_up_when_no_free_code_is_found(): void
    {
        Trip::create(['code' => 'AAAA']);
        $this->useCodes(...array_fill(0, Trip::MAX_CODE_ATTEMPTS, 'AAAA'));

        $this->expectException(RuntimeException::class);
        Trip::open();
    }

    public function test_quotes_are_numbered_q1_q2_and_numbers_are_never_reused(): void
    {
        $this->useCodes('K7QX');

        $q1 = QuoteRequest::create(['avinode_trip_id' => 'ABC123']);
        $q2 = QuoteRequest::create(['avinode_trip_id' => 'abc123']);
        $q2->delete();
        $q3 = QuoteRequest::create(['avinode_trip_id' => 'ABC123']);

        $this->assertSame(['K7QX-Q1', 'K7QX-Q3'], [$q1->reference, $q3->reference]);
        $this->assertSame(1, Trip::count());
    }

    public function test_a_manual_quote_and_a_direct_contract_each_start_a_new_trip(): void
    {
        $this->useCodes('MANU', 'DRCT');

        $manual = QuoteRequest::create(['avinode_trip_id' => null, 'reference_label' => 'MANUAL-1']);
        $contract = Contract::create($this->contractData());

        $this->assertSame('MANU-Q1', $manual->reference);
        $this->assertSame('DRCT-C', $contract->reference);
        $this->assertNotSame($manual->trip_id, $contract->trip_id);
        $this->assertSame($contract->client_id, $contract->trip->client_id);
    }

    public function test_pulling_an_avinode_id_again_reuses_its_trip_and_quote(): void
    {
        $this->mockSearcher(times: 2);

        $this->get(route('quotes.index', ['trip_id' => 'pj356h']))->assertOk();
        $this->get(route('quotes.index', ['trip_id' => 'PJ356H']))->assertOk();

        $this->assertSame(1, Trip::count());
        $this->assertSame(1, QuoteRequest::count());
        $this->assertSame('PJ356H', Trip::first()->avinode_trip_id);
        $this->assertSame(Trip::first()->code.'-Q1', QuoteRequest::first()->reference);
    }

    public function test_a_contract_from_a_quote_keeps_the_trip_id_then_c2(): void
    {
        $this->mockSearcher();
        $this->useCodes('K7QX');

        $quote = QuoteRequest::create(['avinode_trip_id' => 'TRIP01', 'client_id' => $this->client()->id]);
        $offer = QuoteOffer::create([
            'quote_request_id' => $quote->id, 'operator_name' => 'X', 'aircraft_type' => 'Global Express XRS',
            'aircraft_registration' => 'XX-AAA', 'offered_price' => 41000, 'offered_currency' => 'EUR',
            'raw_email_body' => file_get_contents(__DIR__.'/../fixtures/avinode-emails/legs-1-one-way.txt'), 'source' => 'email',
        ]);

        $this->post(route('quote-offers.generate-contract', $offer))->assertRedirect();
        $this->post(route('quote-offers.generate-contract', $offer))->assertRedirect();

        $this->assertSame(['K7QX-C', 'K7QX-C2'], Contract::orderBy('id')->pluck('reference')->all());
        $this->assertSame([$quote->trip_id], Contract::pluck('trip_id')->unique()->values()->all());
        $this->assertNull(Contract::first()->reference_number, 'the old monthly number is no longer generated');

        // Each side links to the other.
        $this->get(route('quotes.show', $quote))->assertInertia(fn ($page) => $page
            ->where('quoteRequest.reference', 'K7QX-Q1')
            ->where('quoteRequest.trip_contracts.0.reference', 'K7QX-C')
            ->where('quoteRequest.trip_contracts.1.reference', 'K7QX-C2'));
        $this->get(route('contracts.edit', Contract::first()))->assertInertia(fn ($page) => $page
            ->where('contract.reference', 'K7QX-C')
            ->where('tripQuotes.0.reference', 'K7QX-Q1'));
    }

    public function test_both_lists_find_the_trip_id_in_lowercase_and_stay_newest_first(): void
    {
        $this->mockSearcher();
        $this->useCodes('K7QX', 'ZZZZ');

        $quote = QuoteRequest::create(['avinode_trip_id' => 'PJ356H']);
        $this->travel(1)->minutes();
        QuoteRequest::create(['avinode_trip_id' => 'OTHER1']);
        $contract = (new Contract)->forceFill(['trip_id' => $quote->trip_id])->fill($this->contractData());
        $contract->save();

        $this->get(route('quotes.index', ['search' => 'k7qx']))->assertInertia(fn ($page) => $page
            ->has('quotes.data', 1)
            ->where('quotes.data.0.reference', 'K7QX-Q1')
            ->where('quotes.data.0.avinode_trip_id', 'PJ356H'));
        $this->get(route('quotes.index'))->assertInertia(fn ($page) => $page
            ->where('quotes.data.0.reference', 'ZZZZ-Q1')
            ->where('quotes.data.1.reference', 'K7QX-Q1'));

        $this->get(route('contracts.index', ['search' => 'k7qx-c']))->assertInertia(fn ($page) => $page
            ->has('contracts.data', 1)
            ->where('contracts.data.0.reference', 'K7QX-C')
            ->where('filters.search', 'k7qx-c'));
        $this->get(route('contracts.index', ['search' => 'pj356h']))->assertInertia(fn ($page) => $page->has('contracts.data', 1));
        $this->get(route('contracts.index', ['search' => 'nothing']))->assertInertia(fn ($page) => $page->has('contracts.data', 0));
    }

    public function test_the_contract_pdf_is_named_after_the_trip_reference(): void
    {
        $this->useCodes('K7QX');
        $contract = Contract::create($this->contractData());

        $this->get(route('contracts.pdf', $contract))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=Premier-Sky-Contract-K7QX-C.pdf');
    }

    public function test_backfill_groups_by_avinode_links_contracts_and_writes_exactly_the_plan(): void
    {
        Storage::fake('local');
        $otp = Airport::create(['name' => 'Otopeni', 'icao_code' => 'LROP', 'iata_code' => 'OTP', 'country' => 'Romania', 'latitude' => 44.57, 'longitude' => 26.08, 'timezone' => 'Europe/Bucharest']);
        $vie = Airport::create(['name' => 'Vienna', 'icao_code' => 'LOWW', 'iata_code' => 'VIE', 'country' => 'Austria', 'latitude' => 48.11, 'longitude' => 16.57, 'timezone' => 'Europe/Vienna']);
        $acme = $this->client('Acme');

        $quoteA = QuoteRequest::create(['avinode_trip_id' => 'AAA111', 'client_id' => $acme->id, 'quotation_reference' => '12-2026/Q01']);
        $quoteA->forceFill(['leg_count' => 1, 'first_flight_date' => '2026-12-12', 'route_departure_icao' => 'LROP', 'route_arrival_icao' => 'LOWW'])->save();
        $quoteA2 = QuoteRequest::create(['avinode_trip_id' => 'aaa111']);
        $quoteB = QuoteRequest::create(['avinode_trip_id' => 'BBB222']);
        $matched = Contract::create($this->contractData(['client_id' => $acme->id, 'reference_number' => '12-2026/01']));
        ContractLeg::create([
            'contract_id' => $matched->id, 'leg_number' => 1, 'departure_airport_id' => $otp->id, 'arrival_airport_id' => $vie->id,
            'flight_date' => '2026-12-12', 'departure_time' => '09:00', 'pax' => 2,
        ]);
        $unmatched = Contract::create($this->contractData(['reference_number' => '12-2026/02']));
        $linked = Contract::create($this->contractData(['reference_number' => '12-2026/03']));

        // Back to how records from before trips looked.
        DB::table('quote_requests')->update(['trip_id' => null, 'version' => null, 'reference' => null, 'updated_at' => '2026-12-01 00:00:00']);
        DB::table('contracts')->update(['trip_id' => null, 'version' => null, 'reference' => null]);
        DB::table('trips')->delete();

        $this->useCodes('AAAA', 'BBBB', 'UNMT', 'LNKD', 'XXXX');

        $this->artisan('trips:backfill', ['--link' => ["{$linked->id}:{$quoteB->id}"]])
            ->expectsOutputToContain('AAAA-Q2')
            ->expectsOutputToContain('same client, date and route')
            ->expectsOutputToContain('no matching quote')
            ->expectsOutputToContain('linked by hand')
            ->expectsOutputToContain('Nothing was changed')
            ->assertSuccessful();
        $this->assertSame(0, Trip::count());
        $this->assertNull($quoteA->fresh()->reference);

        // The codes are random: --apply writes the ones shown, not new ones.
        $this->useCodes('NEW1', 'NEW2', 'NEW3');
        $this->artisan('trips:backfill', ['--apply' => true])
            ->expectsOutputToContain('6 record(s) given a Trip ID')
            ->assertSuccessful();

        $this->assertSame('AAAA-Q1', $quoteA->fresh()->reference);
        $this->assertSame('AAAA-Q2', $quoteA2->fresh()->reference);
        $this->assertSame('BBBB-Q1', $quoteB->fresh()->reference);
        $this->assertSame('AAAA-C', $matched->fresh()->reference);
        $this->assertSame('UNMT-C', $unmatched->fresh()->reference);
        $this->assertSame('BBBB-C', $linked->fresh()->reference);
        $this->assertSame('12-2026/Q01', $quoteA->fresh()->quotation_reference);
        $this->assertSame('2026-12-01 00:00:00', $quoteA->fresh()->updated_at->format('Y-m-d H:i:s'));
        $this->assertSame('AAA111', Trip::where('code', 'AAAA')->value('avinode_trip_id'));
        $this->assertSame($acme->id, Trip::where('code', 'AAAA')->value('client_id'));

        // The counters carry on from the backfill.
        $this->assertSame('AAAA-Q3', QuoteRequest::create(['avinode_trip_id' => 'AAA111'])->reference);
        $this->assertFalse(Storage::exists(BackfillTrips::PLAN_PATH));

        $this->artisan('trips:backfill')->expectsOutputToContain('already has a Trip ID')->assertSuccessful();
    }

    public function test_backfill_refuses_a_stale_plan_or_a_missing_one(): void
    {
        Storage::fake('local');
        $this->artisan('trips:backfill', ['--apply' => true])->expectsOutputToContain('No plan')->assertFailed();

        $quote = QuoteRequest::create(['avinode_trip_id' => 'AAA111']);
        DB::table('quote_requests')->update(['trip_id' => null, 'version' => null, 'reference' => null]);
        DB::table('trips')->delete();

        $this->artisan('trips:backfill')->assertSuccessful();
        // A new record appears after the plan was shown.
        DB::table('quote_requests')->insert(['avinode_trip_id' => 'NEW222', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('trips:backfill', ['--apply' => true])->expectsOutputToContain('changed since the plan')->assertFailed();
        $this->assertNull($quote->fresh()->trip_id);

        $this->artisan('trips:backfill', ['--link' => ['nope']])->assertFailed();
    }
}
