<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Contract;
use App\Models\ContractLeg;
use App\Models\QuoteOffer;
use App\Models\QuoteRequest;
use App\Models\Trip;
use App\Models\User;
use App\Services\QuoteEmailSearcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Covers the Quotes page's search-history list added on top of
 * QuoteController::index — the mailbox itself is never touched here
 * (QuoteEmailSearcher is mocked), since these tests are only about how
 * history is built and when a pull is (or isn't) triggered.
 */
class QuoteHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function actingUser(): User
    {
        return User::factory()->create();
    }

    /**
     * search() should never be called at all when no trip_id is given —
     * this is just the plain history-list page load.
     */
    private function mockSearcherNeverCalled(): void
    {
        $mock = Mockery::mock(QuoteEmailSearcher::class);
        $mock->shouldNotReceive('search');
        $this->app->instance(QuoteEmailSearcher::class, $mock);
    }

    private function mockSearcherReturning(string $tripId, array $emails): void
    {
        $mock = Mockery::mock(QuoteEmailSearcher::class);
        $mock->shouldReceive('search')
            ->once()
            ->with($tripId)
            ->andReturn([
                'emails' => $emails,
                'total_matches' => count($emails),
                'truncated' => false,
                'search_scope' => 'subject',
            ]);
        $this->app->instance(QuoteEmailSearcher::class, $mock);
    }

    public function test_list_shows_every_quote_newest_first(): void
    {
        $this->mockSearcherNeverCalled();

        $older = QuoteRequest::create(['avinode_trip_id' => 'OLDONE', 'status' => 'pending']);
        $older->created_at = now()->subDay();
        $older->save();

        $newer = QuoteRequest::create(['avinode_trip_id' => 'NEWONE', 'status' => 'offers_received']);

        $response = $this->actingAs($this->actingUser())->get(route('quotes.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('Quotes/List')
            ->has('quotes.data', 2)
            ->where('quotes.data.0.avinode_trip_id', 'NEWONE')
            ->where('quotes.data.1.avinode_trip_id', 'OLDONE')
        );
    }

    /**
     * A quote saved before the route summary was stored still shows its
     * route and first flight date, worked out from its email.
     */
    public function test_list_shows_route_from_the_email_when_no_summary_is_stored(): void
    {
        $this->mockSearcherNeverCalled();

        $quoteRequest = QuoteRequest::create(['avinode_trip_id' => 'SCHED1', 'status' => 'offers_received']);
        $quoteRequest->offers()->create([
            'operator_name' => 'EGT JET LTD.',
            'aircraft_type' => 'Challenger 605',
            'aircraft_registration' => 'LZ-VPI',
            'offered_price' => 37000,
            'offered_currency' => 'EUR',
            'raw_email_body' => file_get_contents(
                __DIR__.'/../fixtures/avinode-emails/sample-3-egt-existing-tail.txt'
            ),
        ]);

        $response = $this->actingAs($this->actingUser())->get(route('quotes.index'));

        $response->assertInertia(fn ($page) => $page
            ->where('quotes.data.0.first_flight_date', '04 Aug 2026')
            ->where('quotes.data.0.departure_icao', 'LFMN')
            ->where('quotes.data.0.arrival_icao', 'LATI')
            ->where('quotes.data.0.extra_legs', 0)
        );
    }

    /**
     * An email with no operator schedule block still has the requested
     * Itinerary line to take the route from.
     */
    public function test_list_route_comes_from_the_itinerary_line_without_a_detail_block(): void
    {
        $this->mockSearcherNeverCalled();

        $quoteRequest = QuoteRequest::create(['avinode_trip_id' => 'SCHED2', 'status' => 'offers_received']);
        $quoteRequest->offers()->create([
            'operator_name' => 'VistaJet GmbH',
            'aircraft_type' => 'Legacy 650',
            'offered_price' => 32070,
            'offered_currency' => 'EUR',
            'raw_email_body' => file_get_contents(
                __DIR__.'/../fixtures/avinode-emails/sample-1-vistajet-floating-fleet.txt'
            ),
        ]);

        $response = $this->actingAs($this->actingUser())->get(route('quotes.index'));

        $response->assertInertia(fn ($page) => $page
            ->where('quotes.data.0.departure_icao', 'LFMN')
            ->where('quotes.data.0.arrival_icao', 'LATI')
        );
    }

    /**
     * A trip with no offers yet (still pending) has no route to show.
     */
    public function test_list_route_is_empty_when_the_trip_has_no_offers(): void
    {
        $this->mockSearcherNeverCalled();

        QuoteRequest::create(['avinode_trip_id' => 'SCHED3', 'status' => 'pending']);

        $response = $this->actingAs($this->actingUser())->get(route('quotes.index'));

        $response->assertInertia(fn ($page) => $page
            ->where('quotes.data.0.departure_icao', null)
            ->where('quotes.data.0.first_flight_date', null)
        );
    }

    public function test_list_shows_offers_count_and_status(): void
    {
        $this->mockSearcherNeverCalled();

        $quoteRequest = QuoteRequest::create(['avinode_trip_id' => 'ABC123', 'status' => 'offers_received']);
        $quoteRequest->offers()->create([
            'operator_name' => 'Test Air',
            'aircraft_type' => 'Challenger 604',
            'offered_price' => 10000,
            'offered_currency' => 'EUR',
            'raw_email_body' => '',
        ]);

        $response = $this->actingAs($this->actingUser())->get(route('quotes.index'));

        $response->assertInertia(fn ($page) => $page
            ->where('quotes.data.0.offers_count', 1)
            ->where('quotes.data.0.status', 'draft')
        );
    }

    /**
     * Clicking a trip ID from history (view=1) loads whatever's already
     * stored without hitting the mailbox at all.
     */
    public function test_viewing_an_existing_trip_from_history_does_not_pull_the_mailbox(): void
    {
        $this->mockSearcherNeverCalled();

        $quoteRequest = QuoteRequest::create(['avinode_trip_id' => 'NOPULL1', 'status' => 'offers_received']);
        $quoteRequest->offers()->create([
            'operator_name' => 'Test Air',
            'aircraft_type' => 'Challenger 604',
            'offered_price' => 10000,
            'offered_currency' => 'EUR',
            'raw_email_body' => '',
        ]);

        $response = $this->actingAs($this->actingUser())
            ->get(route('quotes.index', ['trip_id' => 'NOPULL1', 'view' => 1]));

        $response->assertInertia(fn ($page) => $page
            ->where('pulled', false)
            ->has('offers', 1)
        );
    }

    /**
     * The history list's "Refresh" button (trip_id with no view flag) runs
     * a normal live pull, same as the main search form.
     */
    public function test_refreshing_an_existing_trip_pulls_the_mailbox_again(): void
    {
        QuoteRequest::create(['avinode_trip_id' => 'PULLME1', 'status' => 'pending']);

        $this->mockSearcherReturning('PULLME1', [
            [
                'from' => 'Avinode <system@avinode.com>',
                'subject' => 'Accepted: PULLME1',
                'date' => null,
                'body' => "Aircraft\nACCEPTED 10,000 EUR Challenger 604, D-TEST\n\nSeller\nTest Air\n",
            ],
        ]);

        $response = $this->actingAs($this->actingUser())
            ->get(route('quotes.index', ['trip_id' => 'PULLME1']));

        $response->assertInertia(fn ($page) => $page
            ->where('pulled', true)
            ->has('offers', 1)
        );
    }

    /**
     * A trip ID with no history row yet always pulls, even if `view=1` is
     * somehow passed — there's nothing stored to fall back to showing.
     */
    public function test_a_brand_new_trip_id_pulls_even_with_the_view_flag(): void
    {
        $this->mockSearcherReturning('BRANDNEW', []);

        $response = $this->actingAs($this->actingUser())
            ->get(route('quotes.index', ['trip_id' => 'BRANDNEW', 'view' => 1]));

        $response->assertInertia(fn ($page) => $page->where('pulled', true));

        $this->assertDatabaseHas('quote_requests', ['avinode_trip_id' => 'BRANDNEW']);
    }

    /**
     * A lower/mixed-case trip ID typed into the search form is normalized
     * to uppercase before it's ever used — both what's searched/stored and
     * what's echoed back as the current trip ID.
     */
    public function test_a_new_trip_id_is_normalized_to_uppercase_on_first_search(): void
    {
        $this->mockSearcherReturning('MIXEDUP', []);

        $response = $this->actingAs($this->actingUser())
            ->get(route('quotes.index', ['trip_id' => 'MixedUp']));

        $response->assertInertia(fn ($page) => $page->where('tripId', 'MIXEDUP'));

        // Compared in PHP: a case-insensitive database collation would match
        // 'MixedUp' against the stored 'MIXEDUP' in a WHERE clause.
        $this->assertSame(['MIXEDUP'], QuoteRequest::pluck('avinode_trip_id')->all());
    }

    /**
     * The Avinode trip ID is unique per trip, not per quote: a second
     * quote with the same Avinode ID (any casing) joins the same trip as
     * its next version, and the database itself refuses a second trip.
     */
    public function test_a_case_variant_avinode_id_joins_the_same_trip(): void
    {
        $first = QuoteRequest::create(['avinode_trip_id' => 'CASE1', 'status' => 'pending']);
        $second = QuoteRequest::create(['avinode_trip_id' => 'case1', 'status' => 'pending']);

        $this->assertSame($first->trip_id, $second->trip_id);
        $this->assertSame('CASE1', $second->avinode_trip_id);
        $this->assertSame(2, $second->version);

        $this->expectException(UniqueConstraintViolationException::class);
        Trip::create(['code' => 'ZZZZ', 'avinode_trip_id' => 'CASE1']);
    }

    /**
     * Searching a trip ID already on file under different casing reuses
     * that row instead of creating a case-variant duplicate — the actual
     * bug this whole normalization pass fixes.
     */
    public function test_searching_an_existing_trip_under_different_casing_reuses_the_same_row(): void
    {
        $existing = QuoteRequest::create(['avinode_trip_id' => 'REUSE1', 'status' => 'pending']);

        $this->mockSearcherReturning('REUSE1', []);

        $response = $this->actingAs($this->actingUser())
            ->get(route('quotes.index', ['trip_id' => 'reuse1']));

        $response->assertInertia(fn ($page) => $page->where('quoteRequest.id', $existing->id));

        $this->assertSame(1, QuoteRequest::count());
    }

    /**
     * Deleting one trip removes its QuoteRequest and every quote_offers
     * row hanging off it (ON DELETE CASCADE, reinforced in the
     * controller), and lands back on the history page.
     */
    public function test_deleting_a_trip_removes_it_and_cascade_deletes_its_offers(): void
    {
        $quoteRequest = QuoteRequest::create(['avinode_trip_id' => 'DELME1', 'status' => 'offers_received']);
        $offer = $quoteRequest->offers()->create([
            'operator_name' => 'Test Air',
            'aircraft_type' => 'Challenger 604',
            'offered_price' => 10000,
            'offered_currency' => 'EUR',
            'raw_email_body' => '',
        ]);

        $this->actingAs($this->actingUser())
            ->delete(route('quote-requests.destroy', $quoteRequest))
            ->assertRedirect(route('quotes.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('quote_requests', ['id' => $quoteRequest->id]);
        $this->assertDatabaseMissing('quote_offers', ['id' => $offer->id]);
        $this->assertSame(0, QuoteOffer::count());
    }

    public function test_deleting_one_quote_of_a_trip_keeps_the_others_and_the_trip(): void
    {
        $first = QuoteRequest::create(['avinode_trip_id' => 'KEEPQ1', 'status' => 'pending']);
        $second = QuoteRequest::create(['avinode_trip_id' => 'KEEPQ1', 'status' => 'pending']);

        $this->actingAs($this->actingUser())
            ->delete(route('quote-requests.destroy', $second))
            ->assertRedirect(route('quotes.index'));

        $this->assertDatabaseHas('quote_requests', ['id' => $first->id]);
        $this->assertDatabaseMissing('quote_requests', ['id' => $second->id]);
        $this->assertDatabaseHas('trips', ['id' => $first->trip_id]);
    }

    /**
     * The guarantee: a Contract created by the real "Generate Contract"
     * flow is linked only through the trip, never to the quote — so deleting the trip it came from (and
     * every quote_offers row with it) leaves that Contract and its leg
     * byte-for-byte unchanged.
     */
    public function test_deleting_a_trip_leaves_a_contract_generated_from_it_fully_intact(): void
    {
        $this->mockSearcherNeverCalled();

        $client = Client::create(['company_name' => 'Acme Charter']);
        $quoteRequest = QuoteRequest::create([
            'avinode_trip_id' => 'KEEPCON',
            'status' => 'offers_received',
            'client_id' => $client->id,
        ]);
        $offer = $quoteRequest->offers()->create([
            'operator_name' => 'EGT JET LTD.',
            'aircraft_type' => 'Challenger 605',
            'aircraft_registration' => 'LZ-VPI',
            'offered_price' => 37000,
            'offered_currency' => 'EUR',
            'raw_email_body' => file_get_contents(
                __DIR__.'/../fixtures/avinode-emails/sample-3-egt-existing-tail.txt'
            ),
        ]);

        // Real flow — the same endpoint the "Generate Contract" button hits.
        $this->actingAs($this->actingUser())
            ->post(route('quote-offers.generate-contract', $offer))
            ->assertRedirect();

        $contract = Contract::latest('id')->firstOrFail();
        $leg = $contract->legs()->firstOrFail();
        $contractBefore = $contract->fresh()->getRawOriginal();
        $legBefore = $leg->fresh()->getRawOriginal();

        // Delete the trip the contract was generated from.
        $this->actingAs($this->actingUser())
            ->delete(route('quote-requests.destroy', $quoteRequest))
            ->assertRedirect(route('quotes.index'));

        $this->assertDatabaseMissing('quote_requests', ['id' => $quoteRequest->id]);
        $this->assertDatabaseMissing('quote_offers', ['id' => $offer->id]);

        $this->assertSame(1, Contract::count());
        $this->assertSame(1, ContractLeg::count());
        $this->assertEquals($contractBefore, Contract::find($contract->id)?->getRawOriginal());
        $this->assertEquals($legBefore, ContractLeg::find($leg->id)?->getRawOriginal());
    }
}
